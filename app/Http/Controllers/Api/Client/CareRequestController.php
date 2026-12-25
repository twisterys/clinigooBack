<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Client\CareRequestStoreRequest;
use App\Http\Requests\Api\Client\CareRequestUpdateRequest;
use App\Jobs\NotifyMatchingProfessionals;
use App\Models\AppNotification;
use App\Models\CareRequest;
use App\Models\CareRequestOffer;
use App\Models\Visit;
use App\Services\CareRequestService;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CareRequestController extends Controller
{
    public function __construct(
        protected CareRequestService $careRequestService,
        protected NotificationService $notificationService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $careRequests = $this->careRequestService->getForUser(auth()->id());

        return response()->json([
            'data' => $careRequests,
        ]);
    }

    public function store(CareRequestStoreRequest $request): JsonResponse
    {
        $activeRequest = CareRequest::where('user_id', auth()->id())
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->latest('id')
            ->first();

        if ($activeRequest) {
            return response()->json([
                'code' => 'ACTIVE_CARE_REQUEST_EXISTS',
                'message' => 'Vous avez déjà une demande de soin en cours. Veuillez attendre qu\'elle soit terminée ou annulée avant d\'en créer une nouvelle.',
                'active_care_request_id' => $activeRequest->id,
            ], 409);
        }

        $rawDocuments = $request->file('documents', []);
        $documents = is_array($rawDocuments)
            ? $rawDocuments
            : ($rawDocuments ? [$rawDocuments] : []);

        $careRequest = $this->careRequestService->store(
            auth()->id(),
            $request->validated(),
            $documents,
        );

        try {
            NotifyMatchingProfessionals::dispatch($careRequest->id);
        } catch (\Throwable $e) {
            // Never fail care request creation if notification dispatch fails
            report($e);
        }

        return response()->json($careRequest, 201);
    }

    public function show(
        Request $request,
        CareRequest $careRequest,
    ): JsonResponse {
        $viewerId = auth()->id();

        if ($careRequest->user_id !== $viewerId) {
            return response()->json(
                ['message' => 'Accès refusé à cette demande.'],
                403,
            );
        }

        $careRequest->load([
            'documents',
            'service',
            'profession',
            'beneficiary',
            'address',
            'assignedProfessional.professionalProfile.profession',
            'offers.professional.professionalProfile.profession',
            'visit' => fn ($q) => $q->withCount([
                'messages as unread_messages_count' => fn ($mq) => $mq
                    ->where('sender_id', '!=', $viewerId)
                    ->whereNull('read_at'),
            ]),
        ]);
        $careRequest->setAttribute(
            'unread_messages_count',
            (int) ($careRequest->visit?->unread_messages_count ?? 0),
        );
        $careRequest->setAttribute(
            'search_status',
            $this->notificationService->getSearchStatusForCareRequest($careRequest),
        );

        return response()->json($careRequest);
    }

    public function update(
        CareRequestUpdateRequest $request,
        CareRequest $careRequest,
    ): JsonResponse {
        if ($careRequest->user_id !== auth()->id()) {
            return response()->json(
                ['message' => 'Accès refusé à cette demande.'],
                403,
            );
        }

        $validated = $request->validated();

        if (($validated['status'] ?? null) === 'cancelled') {
            $hasLockedVisit = Visit::where('care_request_id', $careRequest->id)
                ->whereIn('status', [
                    Visit::STATUS_IN_PROGRESS,
                    Visit::STATUS_COMPLETED,
                ])
                ->exists();

            if (
                $hasLockedVisit ||
                in_array($careRequest->status, ['in_progress', 'completed'], true)
            ) {
                return response()->json(
                    [
                        'message' => 'Impossible d\'annuler une demande dont la visite est déjà en cours ou terminée.',
                    ],
                    422,
                );
            }
        }

        $careRequest = $this->careRequestService->update(
            $careRequest,
            $validated,
        );

        return response()->json($careRequest);
    }

    /**
     * Patient accepts a professional's counter-offer -> assigns the care request.
     */
    public function acceptOffer(
        Request $request,
        CareRequest $careRequest,
        CareRequestOffer $offer,
    ): JsonResponse {
        if (
            $careRequest->user_id !== auth()->id() ||
            $offer->care_request_id !== $careRequest->id
        ) {
            return response()->json(
                ['message' => 'Offre introuvable ou accès refusé.'],
                403,
            );
        }

        $result = DB::transaction(function () use ($careRequest, $offer) {
            /** @var CareRequest $locked */
            $locked = CareRequest::where('id', $careRequest->id)
                ->lockForUpdate()
                ->firstOrFail();
            /** @var CareRequestOffer $lockedOffer */
            $lockedOffer = CareRequestOffer::where('id', $offer->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $locked->assigned_professional_id !== null ||
                $lockedOffer->status !== CareRequestOffer::STATUS_PENDING
            ) {
                return null;
            }

            $lockedOffer
                ->forceFill([
                    'status' => CareRequestOffer::STATUS_ACCEPTED,
                    'responded_at' => now(),
                ])
                ->save();

            $notSelectedProfessionalIds = $locked->offers()
                ->where('id', '!=', $lockedOffer->id)
                ->where('professional_id', '!=', $lockedOffer->professional_id)
                ->where('status', CareRequestOffer::STATUS_PENDING)
                ->pluck('professional_id');

            // Delete all other offers once the patient accepts one
            $locked->offers()->where('id', '!=', $lockedOffer->id)->delete();

            $finalDate =
                $lockedOffer->proposed_date?->format('Y-m-d') ??
                $locked->date?->format('Y-m-d');
            $finalTime = $lockedOffer->proposed_time ?? $locked->time;
            $scheduledAt = $locked->scheduled_at;
            if ($finalDate && $finalTime) {
                try {
                    $scheduledAt = Carbon::parse("{$finalDate} {$finalTime}");
                } catch (\Throwable) {
                    // Keep existing scheduled_at if time format is non-standard
                }
            }

            $locked
                ->forceFill([
                    'assigned_professional_id' => $lockedOffer->professional_id,
                    'assigned_at' => now(),
                    'agreed_price' => $lockedOffer->proposed_price,
                    'date' => $finalDate,
                    'time' => $finalTime,
                    'scheduled_at' => $scheduledAt,
                    'status' => 'scheduled',
                ])
                ->save();

            $visit = Visit::create([
                'care_request_id' => $locked->id,
                'care_request_offer_id' => $lockedOffer->id,
                'professional_id' => $lockedOffer->professional_id,
                'patient_id' => $locked->user_id,
                'beneficiary_id' => $locked->beneficiary_id,
                'service_id' => $locked->service_id,
                'address_id' => $locked->address_id,
                'price' => (float) $lockedOffer->proposed_price,
                'visit_date' => $finalDate,
                'visit_time' => $finalTime,
                'scheduled_at' => $scheduledAt,
                'status' => Visit::STATUS_SCHEDULED,
                'notes' => $lockedOffer->message ?:
                    ($locked->description ?:
                    $locked->notes),
            ]);

            $fresh = $locked->fresh([
                'documents',
                'service',
                'profession',
                'beneficiary',
                'address',
                'assignedProfessional.professionalProfile.profession',
                'offers.professional.professionalProfile.profession',
                'visit',
            ]);

            return [
                'care_request' => $fresh,
                'visit' => $visit,
                'not_selected_professional_ids' => $notSelectedProfessionalIds,
            ];
        });

        if (! $result) {
            return response()->json(
                [
                    'message' => 'Cette offre ne peut plus être acceptée.',
                ],
                409,
            );
        }

        try {
            /** @var Visit $createdVisit */
            $createdVisit = $result['visit'];
            /** @var CareRequest $freshRequest */
            $freshRequest = $result['care_request'];
            $serviceName = $freshRequest->service?->name ?? 'Soin à domicile';
            $this->notificationService->notify(
                (int) $createdVisit->professional_id,
                AppNotification::TYPE_OFFER_ACCEPTED,
                'Offre acceptée !',
                "Le patient a accepté votre offre pour {$serviceName}. Votre visite est maintenant programmée.",
                [
                    'care_request_id' => $freshRequest->id,
                    'visit_id' => $createdVisit->id,
                    'service_name' => $serviceName,
                ],
            );
            $this->notificationService->notifyMany(
                $result['not_selected_professional_ids'],
                AppNotification::TYPE_OFFER_NOT_SELECTED,
                'Offre non retenue',
                "Le patient a choisi un autre professionnel pour {$serviceName}.",
                [
                    'care_request_id' => $freshRequest->id,
                    'service_name' => $serviceName,
                ],
            );
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json([
            'message' => 'Offre acceptée ! Le professionnel est assigné à votre demande et la visite a été créée.',
            'care_request' => $result['care_request'],
            'visit' => $result['visit'],
        ]);
    }

    /**
     * Patient refuses a professional's counter-offer -> care request stays open for re-offer or direct accept.
     */
    public function refuseOffer(
        Request $request,
        CareRequest $careRequest,
        CareRequestOffer $offer,
    ): JsonResponse {
        if (
            $careRequest->user_id !== auth()->id() ||
            $offer->care_request_id !== $careRequest->id
        ) {
            return response()->json(
                ['message' => 'Offre introuvable ou accès refusé.'],
                403,
            );
        }

        if ($offer->status !== CareRequestOffer::STATUS_PENDING) {
            return response()->json(
                [
                    'message' => 'Cette offre a déjà reçu une réponse.',
                ],
                409,
            );
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $offer
            ->forceFill([
                'status' => CareRequestOffer::STATUS_REFUSED,
                'refusal_reason' => isset($validated['reason'])
                    ? trim((string) $validated['reason'])
                    : null,
                'responded_at' => now(),
            ])
            ->save();

        try {
            $serviceName = $careRequest->service?->name ?? 'Soin à domicile';
            $this->notificationService->notify(
                (int) $offer->professional_id,
                AppNotification::TYPE_OFFER_REFUSED,
                'Offre refusée',
                "Votre proposition pour {$serviceName} a été refusée. Vous pouvez envoyer une nouvelle offre.",
                [
                    'care_request_id' => $careRequest->id,
                    'offer_id' => $offer->id,
                    'service_name' => $serviceName,
                ],
            );
        } catch (\Throwable $e) {
            report($e);
        }

        $careRequest->load([
            'documents',
            'service',
            'profession',
            'beneficiary',
            'address',
            'assignedProfessional.professionalProfile.profession',
            'offers.professional.professionalProfile.profession',
            'visit',
        ]);

        return response()->json([
            'message' => 'Offre refusée. Le professionnel peut vous faire une nouvelle proposition ou accepter votre demande initiale.',
            'care_request' => $careRequest,
        ]);
    }
}
