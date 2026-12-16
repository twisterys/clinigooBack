<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\CareRequest;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Yajra\DataTables\Facades\DataTables;

class CareRequestService
{
    /**
     * Get DataTables response for care requests.
     */
    public function dataTable(array $filters = []): mixed
    {
        $query = CareRequest::with([
            'service',
            'profession',
            'beneficiary',
            'user.patientProfile',
            'address',
            'documents',
            'assignedProfessional.professionalProfile',
            'visit.reviews.reviewer:id,name',
            'visit.reviews.reviewee:id,name',
        ])->latest('id');

        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $status = $filters['status'];
            if ($status === 'in_progress') {
                $query->whereIn('status', ['in_progress', 'inprogress']);
            } elseif ($status === 'matched') {
                $query->whereIn('status', ['matched', 'confirmed']);
            } elseif ($status === 'pending') {
                $query->whereIn('status', ['pending', 'searching']);
            } else {
                $query->where('status', $status);
            }
        }

        if (
            isset($filters['urgent']) &&
            $filters['urgent'] !== '' &&
            $filters['urgent'] !== 'all'
        ) {
            $isUrgent = filter_var($filters['urgent'], FILTER_VALIDATE_BOOLEAN);
            $query->where('urgent', $isUrgent);
        }

        if (! empty($filters['user_id'])) {
            $query->where('user_id', $filters['user_id']);
        }

        if (! empty($filters['profession_id'])) {
            $query->where('profession_id', (int) $filters['profession_id']);
        }

        if (! empty($filters['service_id'])) {
            $query->where('service_id', (int) $filters['service_id']);
        }

        return DataTables::of($query)
            ->filter(function ($query) use ($filters) {
                if (! empty($filters['search'])) {
                    $search = $filters['search'];
                    $query->where(function ($q) use ($search) {
                        $q->where('reference', 'like', "%{$search}%")
                            ->orWhere('status', 'like', "%{$search}%")
                            ->orWhere('city', 'like', "%{$search}%")
                            ->orWhere('address_line', 'like', "%{$search}%")
                            ->orWhere('notes', 'like', "%{$search}%")
                            ->orWhere('description', 'like', "%{$search}%")
                            ->orWhereHas('user', function ($uq) use ($search) {
                                $uq->where(
                                    'name',
                                    'like',
                                    "%{$search}%",
                                )->orWhere('email', 'like', "%{$search}%");
                            })
                            ->orWhereHas('beneficiary', function ($bq) use (
                                $search,
                            ) {
                                $bq->where(
                                    'first_name',
                                    'like',
                                    "%{$search}%",
                                )->orWhere('last_name', 'like', "%{$search}%");
                            })
                            ->orWhereHas('service', function ($sq) use (
                                $search,
                            ) {
                                $sq->where('name', 'like', "%{$search}%");
                            })
                            ->orWhereHas('profession', function ($pq) use (
                                $search,
                            ) {
                                $pq->where('name', 'like', "%{$search}%");
                            });
                    });
                }
            })
            ->with([
                'status_counts' => $this->getStatusCounts(),
            ])
            ->make(true);
    }

    /**
     * Get counts of care requests grouped by status.
     */
    public function getStatusCounts(): array
    {
        $rawCounts = CareRequest::query()
            ->select('status', DB::raw('count(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status')
            ->toArray();

        $total = CareRequest::count();

        $pending =
            ($rawCounts['pending'] ?? 0) + ($rawCounts['searching'] ?? 0);
        $matched =
            ($rawCounts['matched'] ?? 0) + ($rawCounts['confirmed'] ?? 0);
        $scheduled = $rawCounts['scheduled'] ?? 0;
        $inProgress =
            ($rawCounts['in_progress'] ?? 0) + ($rawCounts['inprogress'] ?? 0);
        $completed = $rawCounts['completed'] ?? 0;
        $cancelled = $rawCounts['cancelled'] ?? 0;

        return [
            'all' => $total,
            'pending' => $pending,
            'matched' => $matched,
            'scheduled' => $scheduled,
            'in_progress' => $inProgress,
            'completed' => $completed,
            'cancelled' => $cancelled,
        ];
    }

    /**
     * Find a care request by id.
     */
    public function find(int|string $id): CareRequest
    {
        return CareRequest::with([
            'service',
            'profession',
            'beneficiary',
            'user.patientProfile',
            'address',
            'documents',
            'assignedProfessional.professionalProfile',
            'visit.reviews.reviewer:id,name',
            'visit.reviews.reviewee:id,name',
        ])->findOrFail($id);
    }

    /**
     * Update the status of a care request on behalf of an administrator.
     */
    public function updateStatus(
        CareRequest $careRequest,
        string $status,
        ?string $notes = null,
    ): CareRequest {
        $updates = ['status' => $status];
        if ($notes !== null) {
            $updates['notes'] = $notes;
        }

        $this->applyUpdates($careRequest, $updates, cancelledByAdmin: true);

        return $careRequest->fresh([
            'service',
            'profession',
            'beneficiary',
            'user.patientProfile',
            'address',
            'documents',
            'assignedProfessional.professionalProfile',
            'visit.reviews.reviewer:id,name',
            'visit.reviews.reviewee:id,name',
        ]);
    }

    /**
     * Delete a care request.
     */
    public function delete(CareRequest $careRequest): void
    {
        $careRequest->delete();
    }

    /**
     * Get all care requests for a user.
     */
    public function getForUser(int $userId): Collection
    {
        $items = CareRequest::with([
            'documents',
            'service',
            'profession',
            'beneficiary',
            'address',
            'assignedProfessional.professionalProfile.profession',
            'offers.professional.professionalProfile.profession',
            'visit' => fn ($q) => $q->withCount([
                'messages as unread_messages_count' => fn ($mq) => $mq
                    ->where('sender_id', '!=', $userId)
                    ->whereNull('read_at'),
            ]),
        ])
            ->where('user_id', $userId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $items->each(function (CareRequest $cr) {
            $cr->setAttribute(
                'unread_messages_count',
                (int) ($cr->visit?->unread_messages_count ?? 0),
            );
        });

        return $items;
    }

    /**
     * Store a new care request.
     *
     * @param  UploadedFile[]  $documents
     */
    public function store(
        int $userId,
        array $data,
        array $documents = [],
    ): CareRequest {
        return DB::transaction(function () use ($userId, $data, $documents) {
            $data['user_id'] = $userId;

            if (empty($data['reference'])) {
                $data['reference'] = 'CLG-'.rand(1000, 9999);
            }

            if (empty($data['uuid'])) {
                $data['uuid'] = (string) Str::uuid();
            }

            if (isset($data['address']) && is_array($data['address'])) {
                if (isset($data['address']['latitude'])) {
                    $data['latitude'] = $data['address']['latitude'];
                }
                if (isset($data['address']['longitude'])) {
                    $data['longitude'] = $data['address']['longitude'];
                }
            }

            if (! empty($data['urgent'])) {
                $data['date'] = null;
                $data['time'] = null;
                $data['scheduled_at'] = now();
            } elseif (! empty($data['date'])) {
                $timeStr = ! empty($data['time']) ? $data['time'] : '00:00';
                $data['scheduled_at'] = Carbon::parse(
                    $data['date'].' '.$timeStr,
                );
            }

            $data['profession_id'] = $this->resolveProfessionId(
                $data['service_id'] ?? null,
                $data['profession_id'] ?? null,
            );

            // Remove non-model attributes
            $modelData = collect($data)
                ->except(['address', 'documents'])
                ->toArray();

            $careRequest = CareRequest::create($modelData);

            $this->uploadDocuments($careRequest, $documents);

            return $careRequest->load([
                'documents',
                'service',
                'profession',
                'beneficiary',
                'address',
            ]);
        });
    }

    /**
     * Update an existing care request.
     */
    public function update(CareRequest $careRequest, array $data): CareRequest
    {
        if (isset($data['description'])) {
            $data['notes'] = $data['description'];
        }

        // Keep profession_id in sync with the service: an explicitly provided
        // profession wins, otherwise derive it from the (new) service.
        if (
            array_key_exists('service_id', $data) ||
            array_key_exists('profession_id', $data)
        ) {
            $data['profession_id'] = $this->resolveProfessionId(
                $data['service_id'] ?? $careRequest->service_id,
                $data['profession_id'] ?? null,
            );
        }

        $this->applyUpdates($careRequest, $data, cancelledByAdmin: false);

        return $careRequest->load([
            'documents',
            'service',
            'profession',
            'beneficiary',
            'address',
        ]);
    }

    /**
     * Resolve the profession for a care request: the explicitly provided
     * profession when present, otherwise the first profession linked to
     * the service (earliest profession_service pivot row).
     */
    protected function resolveProfessionId(
        mixed $serviceId,
        mixed $professionId,
    ): ?int {
        if (! empty($professionId)) {
            return (int) $professionId;
        }

        if (empty($serviceId)) {
            return null;
        }

        $derived = DB::table('profession_service')
            ->where('service_id', (int) $serviceId)
            ->orderBy('created_at')
            ->orderBy('profession_id')
            ->value('profession_id');

        return $derived !== null ? (int) $derived : null;
    }

    /**
     * Persist updates. The first transition to "cancelled" also deletes the offers, cancels
     * open visits and notifies the people affected; repeated cancellations do nothing more.
     *
     * @param  array<string, mixed>  $updates
     */
    protected function applyUpdates(
        CareRequest $careRequest,
        array $updates,
        bool $cancelledByAdmin,
    ): void {
        $professionalIds = DB::transaction(function () use ($careRequest, $updates): ?array {
            $currentStatus = CareRequest::whereKey($careRequest->id)
                ->lockForUpdate()
                ->value('status');

            $isNewCancellation = ($updates['status'] ?? null) === 'cancelled'
                && $currentStatus !== 'cancelled';

            if ($isNewCancellation) {
                $updates['cancelled_at'] = now();
            }

            $careRequest->update($updates);

            return $isNewCancellation ? $this->releaseProfessionals($careRequest) : null;
        });

        if ($professionalIds !== null) {
            $this->notifyCancellation($careRequest, $professionalIds, $cancelledByAdmin);
        }
    }

    /**
     * Delete all offers and cancel non-completed visits.
     *
     * @return array<int, int> Ids of the professionals who were involved in the request.
     */
    protected function releaseProfessionals(CareRequest $careRequest): array
    {
        $professionalIds = $careRequest->offers()->pluck('professional_id')->all();
        $assignedId = CareRequest::whereKey($careRequest->id)->value('assigned_professional_id');
        if ($assignedId) {
            $professionalIds[] = (int) $assignedId;
        }

        $careRequest->offers()->delete();
        Visit::where('care_request_id', $careRequest->id)
            ->where('status', '!=', Visit::STATUS_COMPLETED)
            ->update([
                'status' => Visit::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ]);

        return $professionalIds;
    }

    /**
     * @param  array<int, int>  $professionalIds
     */
    protected function notifyCancellation(
        CareRequest $careRequest,
        array $professionalIds,
        bool $cancelledByAdmin,
    ): void {
        try {
            $notifications = app(NotificationService::class);
            $serviceName = $careRequest->service?->name ?? 'Soin à domicile';
            $author = $cancelledByAdmin ? "l'équipe Clinigoo" : 'le patient';
            $data = [
                'care_request_id' => $careRequest->id,
                'service_name' => $serviceName,
                'cancelled_by' => $cancelledByAdmin ? 'admin' : 'patient',
            ];

            $notifications->notifyMany(
                $professionalIds,
                AppNotification::TYPE_CARE_REQUEST_CANCELLED,
                'Demande annulée',
                "La demande pour {$serviceName} a été annulée par {$author}.",
                $data,
            );

            if ($cancelledByAdmin) {
                $notifications->notify(
                    (int) $careRequest->user_id,
                    AppNotification::TYPE_CARE_REQUEST_CANCELLED,
                    'Demande annulée',
                    "Votre demande pour {$serviceName} a été annulée par {$author}.",
                    $data,
                );
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Upload and attach documents to a care request.
     *
     * @param  UploadedFile[]  $documents
     */
    public function uploadDocuments(
        CareRequest $careRequest,
        array $documents,
    ): void {
        foreach ($documents as $file) {
            if ($file instanceof UploadedFile && $file->isValid()) {
                $path = $file->store('care_requests/documents', 'public');
                $careRequest->documents()->create([
                    'original_name' => $file->getClientOriginalName(),
                    'file_path' => $path,
                    'mime_type' => $file->getClientMimeType(),
                    'file_size' => $file->getSize(),
                ]);
            }
        }
    }
}
