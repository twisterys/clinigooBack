<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Models\CareRequest;
use App\Models\CareRequestOffer;
use App\Models\ProfessionalProfile;
use App\Models\Service;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitReview;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ProfessionalCareRequestController extends Controller
{
    /**
     * Resolve the authenticated professional user and profile.
     *
     * @return array{0: User, 1: ProfessionalProfile}
     */
    protected function authenticatedProfessional(): array
    {
        /** @var User|null $user */
        $user = Auth::guard('api')->user();
        if (! $user || ! $user->isProfessional()) {
            abort(403, 'Accès réservé aux professionnels de santé.');
        }

        /** @var ProfessionalProfile $profile */
        $profile = $user
            ->professionalProfile()
            ->with(['services', 'profession.services'])
            ->firstOrCreate(
                ['user_id' => $user->id],
                ['first_name' => $user->name, 'last_name' => ''],
            );

        return [$user, $profile];
    }

    /**
     * Resolve services authorized for this professional:
     * explicitly assigned services in `professional_service`, falling back to
     * services linked to their profession in `profession_service`.
     *
     * @return Collection<int, Service>
     */
    protected function resolvedServices(
        ProfessionalProfile $profile,
    ): Collection {
        if ($profile->services->isNotEmpty()) {
            return $profile->services;
        }

        if ($profile->profession) {
            return $profile->profession->services;
        }

        return collect();
    }

    /**
     * Format a care request consistently for the professional mobile app.
     *
     * @return array<string, mixed>
     */
    protected function formatForProfessional(
        CareRequest $cr,
        int $proUserId,
    ): array {
        $myOffers = $cr->offers
            ->where('professional_id', $proUserId)
            ->sortByDesc('created_at')
            ->values();

        $latestOffer = $myOffers->first();
        $basePrice =
            (float) ($cr->agreed_price ?? ($cr->service?->base_price ?? 0));

        $dob =
            $cr->beneficiary?->date_of_birth ??
            $cr->user?->patientProfile?->birthday;
        $age = null;
        $dobFormatted = null;
        if ($dob) {
            try {
                $parsedDob = Carbon::parse($dob);
                $age = $parsedDob->age;
                $dobFormatted = $parsedDob->format('Y-m-d');
            } catch (\Throwable) {
                $age = null;
            }
        }

        $gender =
            $cr->beneficiary?->gender ?? $cr->user?->patientProfile?->sexe;

        return [
            'id' => $cr->id,
            'uuid' => $cr->uuid,
            'reference' => $cr->reference ?:
                'REQ-'.str_pad((string) $cr->id, 5, '0', STR_PAD_LEFT),
            'status' => $cr->status,
            'urgent' => (bool) $cr->urgent,
            'date' => $cr->date?->format('Y-m-d') ??
                $cr->scheduled_at?->format('Y-m-d'),
            'time' => $cr->time ?? $cr->scheduled_at?->format('H:i'),
            'scheduled_at' => $cr->scheduled_at?->toIso8601String(),
            'duration_hours' => $cr->duration_hours !== null
                    ? (float) $cr->duration_hours
                    : null,
            'description' => $cr->description,
            'notes' => $cr->notes,
            'base_price' => (float) ($cr->service?->base_price ?? 0),
            'agreed_price' => $cr->agreed_price !== null ? (float) $cr->agreed_price : null,
            'display_price' => $basePrice,
            'is_assigned_to_me' => $cr->assigned_professional_id === $proUserId,
            'is_available' => $cr->assigned_professional_id === null &&
                in_array($cr->status, ['pending', 'searching'], true),
            'visit_id' => $cr->visit?->id,
            'visit_status' => $cr->visit?->status,
            'unread_messages_count' => (int) ($cr->visit?->unread_messages_count ?? 0),
            'assigned_at' => $cr->assigned_at?->toIso8601String(),
            'created_at' => $cr->created_at?->toIso8601String(),
            'service' => $cr->service
                ? [
                    'id' => $cr->service->id,
                    'name' => $cr->service->name,
                    'description' => $cr->service->description,
                    'base_price' => (float) ($cr->service->base_price ?? 0),
                    'duration_minutes' => $cr->service->duration_minutes,
                    'icon' => $cr->service->icon,
                ]
                : null,
            'profession_id' => $cr->profession_id,
            'profession' => $cr->profession
                ? [
                    'id' => $cr->profession->id,
                    'name' => $cr->profession->name,
                    'slug' => $cr->profession->slug,
                ]
                : null,
            'patient' => [
                'name' => $cr->beneficiary
                    ? trim(
                        "{$cr->beneficiary->first_name} {$cr->beneficiary->last_name}",
                    )
                    : $cr->user?->name ?? 'Patient',
                'phone' => $cr->assigned_professional_id === $proUserId
                        ? $cr->beneficiary?->phone ??
                            $cr->user?->patientProfile?->phone
                        : null,
                'gender' => $gender,
                'date_of_birth' => $dobFormatted,
                'age' => $age,
                'relationship' => $cr->beneficiary?->relationship,
                'medical_notes' => $cr->beneficiary?->medical_notes,
                'conditions' => $cr->beneficiary?->conditions,
            ],
            'address' => [
                'label' => $cr->address_label ?? $cr->address?->label,
                'line' => $cr->address_line ?? $cr->address?->address_line,
                'city' => $cr->city ?? $cr->address?->city,
                'instructions' => $cr->address_instructions ?? $cr->address?->instructions,
                'latitude' => ($lat = $cr->latitude ?? $cr->address?->latitude) !== null
                        ? (float) $lat
                        : null,
                'longitude' => ($lng = $cr->longitude ?? $cr->address?->longitude) !== null
                        ? (float) $lng
                        : null,
            ],
            'documents' => $cr->relationLoaded('documents')
                ? $cr->documents
                    ->map(
                        fn ($doc) => [
                            'id' => $doc->id,
                            'original_name' => $doc->original_name,
                            'mime_type' => $doc->mime_type,
                            'file_size' => $doc->file_size,
                            'url' => $doc->url,
                        ],
                    )
                    ->values()
                    ->all()
                : [],
            'my_latest_offer' => $latestOffer
                ? $this->formatOffer($latestOffer)
                : null,
            'my_offers' => $myOffers
                ->map(fn (CareRequestOffer $o) => $this->formatOffer($o))
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatOffer(CareRequestOffer $offer): array
    {
        return [
            'id' => $offer->id,
            'care_request_id' => $offer->care_request_id,
            'professional_id' => $offer->professional_id,
            'proposed_price' => (float) $offer->proposed_price,
            'proposed_date' => $offer->proposed_date?->format('Y-m-d'),
            'proposed_time' => $offer->proposed_time,
            'message' => $offer->message,
            'status' => $offer->status,
            'refusal_reason' => $offer->refusal_reason,
            'responded_at' => $offer->responded_at?->toIso8601String(),
            'created_at' => $offer->created_at?->toIso8601String(),
        ];
    }

    /**
     * Dashboard summary for validated professionals:
     * upcoming care requests, monthly revenue, today's requests, pending requests, and recent care requests.
     */
    public function dashboard(): JsonResponse
    {
        [$user, $profile] = $this->authenticatedProfessional();
        $resolvedServices = $this->resolvedServices($profile);
        $serviceIds = $resolvedServices->pluck('id')->all();
        $today = Carbon::today()->toDateString();
        $monthStart = Carbon::now()->startOfMonth();
        $monthEnd = Carbon::now()->endOfMonth();

        // 1. Upcoming care requests assigned to this professional
        $upcoming = CareRequest::with([
            'service',
            'profession',
            'beneficiary',
            'address',
            'user',
            'offers',
            'visit' => fn ($q) => $q->withCount([
                'messages as unread_messages_count' => fn ($mq) => $mq
                    ->where('sender_id', '!=', $user->id)
                    ->whereNull('read_at'),
            ]),
        ])
            ->where('assigned_professional_id', $user->id)
            ->whereIn('status', ['scheduled', 'confirmed', 'in_progress'])
            ->where(function ($q) use ($today) {
                $q->whereDate('date', '>=', $today)
                    ->orWhere('scheduled_at', '>=', Carbon::today())
                    ->orWhereNull('date');
            })
            ->orderByRaw('COALESCE(scheduled_at, created_at) ASC')
            ->limit(10)
            ->get();

        // 2. Monthly revenue (sum of agreed_price or service base_price for assigned/completed care requests this month)
        $monthlyAssigned = CareRequest::with('service')
            ->where('assigned_professional_id', $user->id)
            ->whereIn('status', [
                'scheduled',
                'confirmed',
                'in_progress',
                'completed',
            ])
            ->whereBetween(DB::raw('COALESCE(assigned_at, created_at)'), [
                $monthStart,
                $monthEnd,
            ])
            ->get();

        $monthlyRevenue = $monthlyAssigned->sum(
            fn (CareRequest $cr) => (float) ($cr->agreed_price ??
                ($cr->service?->base_price ?? 0)),
        );

        // 3. Pending (available matching) care requests count
        $pendingCount = empty($serviceIds)
            ? 0
            : CareRequest::whereNull('assigned_professional_id')
                ->whereIn('status', ['pending', 'searching'])
                ->whereIn('service_id', $serviceIds)
                ->count();

        // 4. Today's care requests (matching available today + my assigned today)
        $todayRequestsCount = CareRequest::where(function ($q) use (
            $user,
            $serviceIds,
        ) {
            $q->where(function ($assigned) use ($user) {
                $assigned->where('assigned_professional_id', $user->id)
                    ->where('status', '!=', 'cancelled');
            });
            if (! empty($serviceIds)) {
                $q->orWhere(function ($sub) use ($serviceIds) {
                    $sub->whereNull('assigned_professional_id')
                        ->whereIn('status', ['pending', 'searching'])
                        ->whereIn('service_id', $serviceIds);
                });
            }
        })
            ->where(function ($q) use ($today) {
                $q->whereDate('date', $today)
                    ->orWhereDate('scheduled_at', $today)
                    ->orWhereDate('created_at', $today);
            })
            ->count();

        // 5. Recent care requests (only open, non-archived requests without a visit)
        $recent = empty($serviceIds)
            ? collect()
            : CareRequest::with([
                'service',
                'profession',
                'beneficiary',
                'address',
                'user',
                'offers',
            ])
                ->whereNull('assigned_professional_id')
                ->whereDoesntHave('visit')
                ->whereIn('status', ['pending', 'searching'])
                ->whereIn('service_id', $serviceIds)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(6)
                ->get();

        // 6. Pro KPIs: visits today, pending offers sent, average patient rating, weekly revenue + 7-day bars
        $visitsTodayCount = Visit::where('professional_id', $user->id)
            ->where('status', '!=', Visit::STATUS_CANCELLED)
            ->where(function ($q) use ($today) {
                $q->whereDate('visit_date', $today)
                    ->orWhereDate('scheduled_at', $today);
            })
            ->count();

        $offersSentCount = CareRequestOffer::where('professional_id', $user->id)
            ->where('status', CareRequestOffer::STATUS_PENDING)
            ->count();

        $avgRatingRaw = VisitReview::where('reviewee_id', $user->id)
            ->where('reviewer_role', VisitReview::ROLE_PATIENT)
            ->avg('rating');
        $averageRating = $avgRatingRaw !== null ? round((float) $avgRatingRaw, 1) : null;

        $weekStart = Carbon::now()->startOfWeek(Carbon::MONDAY);
        $weekEnd = Carbon::now()->endOfWeek(Carbon::SUNDAY);
        $weeklyVisits = Visit::where('professional_id', $user->id)
            ->where('status', '!=', Visit::STATUS_CANCELLED)
            ->where(function ($q) use ($weekStart, $weekEnd) {
                $q->whereBetween('visit_date', [$weekStart->toDateString(), $weekEnd->toDateString()])
                    ->orWhereBetween('scheduled_at', [$weekStart, $weekEnd])
                    ->orWhereBetween('created_at', [$weekStart, $weekEnd]);
            })
            ->get(['price', 'visit_date', 'scheduled_at', 'created_at']);

        $weeklyBars = array_fill(0, 7, 0.0);
        foreach ($weeklyVisits as $v) {
            $refDate = $v->visit_date ?? $v->scheduled_at ?? $v->created_at;
            if ($refDate) {
                $dayIdx = ((int) Carbon::parse($refDate)->dayOfWeekIso) - 1; // 0=Mon..6=Sun
                if ($dayIdx >= 0 && $dayIdx < 7) {
                    $weeklyBars[$dayIdx] += (float) $v->price;
                }
            }
        }
        $weeklyRevenue = array_sum($weeklyBars);

        return response()->json([
            'upcoming_care_requests' => $upcoming
                ->map(
                    fn (CareRequest $cr) => $this->formatForProfessional(
                        $cr,
                        $user->id,
                    ),
                )
                ->values()
                ->all(),
            'stats' => [
                'monthly_revenue' => round($monthlyRevenue, 2),
                'today_requests' => $todayRequestsCount,
                'pending_requests' => $pendingCount,
                'visits_today' => $visitsTodayCount,
                'offers_sent' => $offersSentCount,
                'average_rating' => $averageRating,
                'weekly_revenue' => round($weeklyRevenue, 2),
                'weekly_bars' => array_map(fn ($v) => round($v, 2), $weeklyBars),
            ],
            'recent_care_requests' => $recent
                ->map(
                    fn (CareRequest $cr) => $this->formatForProfessional(
                        $cr,
                        $user->id,
                    ),
                )
                ->values()
                ->all(),
            'services' => $resolvedServices
                ->map(
                    fn ($s) => [
                        'id' => $s->id,
                        'name' => $s->name,
                    ],
                )
                ->values()
                ->all(),
        ]);
    }

    /**
     * List care requests matching the professional's services (excluding requests taken by others).
     */
    public function index(Request $request): JsonResponse
    {
        [$user, $profile] = $this->authenticatedProfessional();
        $resolvedServices = $this->resolvedServices($profile);
        $serviceIds = $resolvedServices->pluck('id')->all();
        $scope = (string) $request->query('scope', 'available'); // available | assigned | all
        $serviceId = $request->query('service_id');
        $date = $request->query('date');

        $query = CareRequest::with([
            'service',
            'profession',
            'beneficiary',
            'address',
            'user',
            'offers',
            'visit' => fn ($q) => $q->withCount([
                'messages as unread_messages_count' => fn ($mq) => $mq
                    ->where('sender_id', '!=', $user->id)
                    ->whereNull('read_at'),
            ]),
        ])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        // Requests transferred to a visit are archived for professionals
        // and only visible in the Visits section.
        if (empty($serviceIds)) {
            return response()->json([
                'data' => [],
                'services' => [],
            ]);
        }

        $query
            ->whereNull('assigned_professional_id')
            ->whereDoesntHave('visit')
            ->whereIn('status', ['pending', 'searching'])
            ->whereIn('service_id', $serviceIds);

        if (! empty($serviceId) && is_numeric($serviceId)) {
            $query->where('service_id', (int) $serviceId);
        }

        $professionId = $request->query('profession_id');
        if (! empty($professionId) && is_numeric($professionId)) {
            $query->where('profession_id', (int) $professionId);
        }

        if (! empty($date)) {
            $query->where(function ($q) use ($date) {
                $q->whereDate('date', $date)->orWhereDate(
                    'scheduled_at',
                    $date,
                );
            });
        }

        $items = $query->get();

        return response()->json([
            'data' => $items
                ->map(
                    fn (CareRequest $cr) => $this->formatForProfessional(
                        $cr,
                        $user->id,
                    ),
                )
                ->values()
                ->all(),
            'services' => $resolvedServices
                ->map(
                    fn ($s) => [
                        'id' => $s->id,
                        'name' => $s->name,
                    ],
                )
                ->values()
                ->all(),
        ]);
    }

    /**
     * Show care request details if available to this professional or assigned to them.
     */
    public function show(CareRequest $careRequest): JsonResponse
    {
        [$user, $profile] = $this->authenticatedProfessional();
        $serviceIds = $this->resolvedServices($profile)->pluck('id')->all();

        if ($careRequest->status === 'cancelled') {
            return response()->json(
                [
                    'code' => 'CARE_REQUEST_CANCELLED',
                    'message' => 'Cette demande a été annulée par le patient et n\'est plus disponible.',
                ],
                410,
            );
        }

        $hasVisit = $careRequest->visit()->exists();
        $isAvailableToMe =
            ! $hasVisit &&
            $careRequest->assigned_professional_id === null &&
            in_array($careRequest->status, ['pending', 'searching'], true) &&
            in_array($careRequest->service_id, $serviceIds, true);

        if (! $isAvailableToMe) {
            return response()->json(
                [
                    'message' => $hasVisit
                        ? 'Cette demande a été transférée en visite et archivée. Retrouvez-la dans vos visites.'
                        : 'Cette demande n\'est plus disponible ou a déjà été prise en charge par un autre professionnel.',
                ],
                403,
            );
        }

        $careRequest->load([
            'service',
            'profession',
            'beneficiary',
            'address',
            'user.patientProfile',
            'offers',
            'documents',
            'visit' => fn ($q) => $q->withCount([
                'messages as unread_messages_count' => fn ($mq) => $mq
                    ->where('sender_id', '!=', $user->id)
                    ->whereNull('read_at'),
            ]),
        ]);

        return response()->json(
            $this->formatForProfessional($careRequest, $user->id),
        );
    }

    /**
     * Accept the base care request by creating a pending offer at the patient's requested
     * date, time, and base price so the patient can confirm among interested professionals.
     */
    public function accept(CareRequest $careRequest): JsonResponse
    {
        [$user, $profile] = $this->authenticatedProfessional();
        $serviceIds = $this->resolvedServices($profile)->pluck('id')->all();

        $inProgressVisitId = Visit::where('professional_id', $user->id)
            ->where('status', Visit::STATUS_IN_PROGRESS)
            ->value('id');

        if ($inProgressVisitId !== null) {
            return response()->json(
                [
                    'code' => 'ACTIVE_VISIT_IN_PROGRESS',
                    'message' => 'Vous avez une visite en cours. Veuillez la terminer avant d\'accepter une nouvelle demande.',
                    'active_visit_id' => $inProgressVisitId,
                ],
                409,
            );
        }

        if (! in_array($careRequest->service_id, $serviceIds, true)) {
            return response()->json(
                [
                    'message' => 'Cette prestation ne fait pas partie de vos services autorisés.',
                ],
                403,
            );
        }

        $result = DB::transaction(function () use ($careRequest, $user) {
            /** @var CareRequest $locked */
            $locked = CareRequest::with('service')
                ->where('id', $careRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === 'cancelled') {
                return ['error' => 'cancelled'];
            }

            if (
                $locked->assigned_professional_id !== null ||
                ! in_array($locked->status, ['pending', 'searching'], true)
            ) {
                return ['error' => 'unavailable'];
            }

            $hasPendingOffer = CareRequestOffer::where('care_request_id', $locked->id)
                ->where('professional_id', $user->id)
                ->where('status', CareRequestOffer::STATUS_PENDING)
                ->exists();

            if ($hasPendingOffer) {
                return ['error' => 'already_offered'];
            }

            $offer = CareRequestOffer::create([
                'care_request_id' => $locked->id,
                'professional_id' => $user->id,
                'proposed_price' => (float) ($locked->service?->base_price ?? 0),
                'proposed_date' => $locked->date?->format('Y-m-d'),
                'proposed_time' => $locked->time,
                'message' => 'Acceptation au tarif et créneau demandés',
                'status' => CareRequestOffer::STATUS_PENDING,
            ]);

            $fresh = $locked->fresh([
                'service',
                'beneficiary',
                'address',
                'user.patientProfile',
                'offers',
                'documents',
            ]);

            return [
                'offer' => $offer,
                'care_request' => $fresh,
            ];
        });

        if (! $result || isset($result['error'])) {
            $error = $result['error'] ?? null;
            if ($error === 'cancelled') {
                return response()->json(
                    [
                        'code' => 'CARE_REQUEST_CANCELLED',
                        'message' => 'Cette demande a été annulée par le patient et n\'est plus disponible.',
                    ],
                    410,
                );
            }

            $isDuplicate = $error === 'already_offered';

            return response()->json(
                [
                    'message' => $isDuplicate
                        ? 'Vous avez déjà envoyé une offre en attente pour cette demande.'
                        : 'Cette demande n\'est plus disponible pour une acceptation.',
                ],
                409,
            );
        }

        try {
            $proName = trim("{$profile->first_name} {$profile->last_name}") ?: $user->name;
            $serviceName = $result['care_request']->service?->name ?? 'votre demande';
            $price = (int) round((float) $result['offer']->proposed_price);
            app(NotificationService::class)->notify(
                (int) $result['care_request']->user_id,
                AppNotification::TYPE_OFFER_RECEIVED,
                'Nouvelle offre reçue',
                "{$proName} a accepté {$serviceName} au tarif de {$price} MAD.",
                [
                    'care_request_id' => $result['care_request']->id,
                    'offer_id' => $result['offer']->id,
                    'offer_kind' => 'accepted',
                    'professional_name' => $proName,
                    'service_name' => $serviceName,
                    'price' => $price,
                ],
            );
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(
            [
                'message' => 'Votre acceptation a été envoyée au patient pour confirmation.',
                'offer' => $this->formatOffer($result['offer']),
                'care_request' => $this->formatForProfessional(
                    $result['care_request'],
                    $user->id,
                ),
            ],
            201,
        );
    }

    /**
     * Submit a counter-offer (price, optional date/time, and message) to the patient.
     * If a previous offer was refused, the professional can re-offer.
     */
    public function makeOffer(
        Request $request,
        CareRequest $careRequest,
    ): JsonResponse {
        [$user, $profile] = $this->authenticatedProfessional();
        $serviceIds = $this->resolvedServices($profile)->pluck('id')->all();

        $inProgressVisitId = Visit::where('professional_id', $user->id)
            ->where('status', Visit::STATUS_IN_PROGRESS)
            ->value('id');

        if ($inProgressVisitId !== null) {
            return response()->json(
                [
                    'code' => 'ACTIVE_VISIT_IN_PROGRESS',
                    'message' => 'Vous avez une visite en cours. Veuillez la terminer avant d\'accepter une nouvelle demande.',
                    'active_visit_id' => $inProgressVisitId,
                ],
                409,
            );
        }

        if (! in_array($careRequest->service_id, $serviceIds, true)) {
            return response()->json(
                [
                    'message' => 'Cette prestation ne fait pas partie de vos services autorisés.',
                ],
                403,
            );
        }

        if ($careRequest->status === 'cancelled') {
            return response()->json(
                [
                    'code' => 'CARE_REQUEST_CANCELLED',
                    'message' => 'Cette demande a été annulée par le patient et n\'est plus disponible.',
                ],
                410,
            );
        }

        if (
            $careRequest->assigned_professional_id !== null ||
            ! in_array($careRequest->status, ['pending', 'searching'], true)
        ) {
            return response()->json(
                [
                    'message' => 'Cette demande n\'est plus disponible pour une offre.',
                ],
                409,
            );
        }

        $validated = $request->validate(
            [
                'proposed_price' => ['required', 'numeric', 'min:0'],
                'proposed_date' => ['nullable', 'date'],
                'proposed_time' => ['nullable', 'string', 'max:20'],
                'message' => ['nullable', 'string', 'max:1000'],
            ],
            [
                'proposed_price.required' => 'Veuillez proposer un tarif (en MAD).',
                'proposed_price.numeric' => 'Le tarif proposé doit être un nombre valide.',
                'proposed_price.min' => 'Le tarif proposé ne peut pas être négatif.',
            ],
        );

        $hasPendingOffer = CareRequestOffer::where('care_request_id', $careRequest->id)
            ->where('professional_id', $user->id)
            ->where('status', CareRequestOffer::STATUS_PENDING)
            ->exists();

        if ($hasPendingOffer) {
            return response()->json(
                [
                    'message' => 'Vous avez déjà envoyé une offre en attente pour cette demande. Attendez la réponse du patient.',
                ],
                409,
            );
        }

        $offer = CareRequestOffer::create([
            'care_request_id' => $careRequest->id,
            'professional_id' => $user->id,
            'proposed_price' => (float) $validated['proposed_price'],
            'proposed_date' => $validated['proposed_date'] ??
                $careRequest->date?->format('Y-m-d'),
            'proposed_time' => $validated['proposed_time'] ?? $careRequest->time,
            'message' => isset($validated['message'])
                ? trim((string) $validated['message'])
                : null,
            'status' => CareRequestOffer::STATUS_PENDING,
        ]);

        $careRequest->load([
            'service',
            'profession',
            'beneficiary',
            'address',
            'user.patientProfile',
            'offers',
            'documents',
            'visit' => fn ($q) => $q->withCount([
                'messages as unread_messages_count' => fn ($mq) => $mq
                    ->where('sender_id', '!=', $user->id)
                    ->whereNull('read_at'),
            ]),
        ]);

        try {
            $proName = trim("{$profile->first_name} {$profile->last_name}") ?: $user->name;
            $serviceName = $careRequest->service?->name ?? 'votre demande';
            $price = (int) round((float) $offer->proposed_price);
            app(NotificationService::class)->notify(
                (int) $careRequest->user_id,
                AppNotification::TYPE_OFFER_RECEIVED,
                'Nouvelle offre reçue',
                "{$proName} vous propose {$price} MAD pour {$serviceName}.",
                [
                    'care_request_id' => $careRequest->id,
                    'offer_id' => $offer->id,
                    'offer_kind' => 'counter_offer',
                    'professional_name' => $proName,
                    'service_name' => $serviceName,
                    'price' => $price,
                ],
            );
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(
            [
                'message' => 'Votre offre a été envoyée au patient.',
                'offer' => $this->formatOffer($offer),
                'care_request' => $this->formatForProfessional(
                    $careRequest,
                    $user->id,
                ),
            ],
            201,
        );
    }
}
