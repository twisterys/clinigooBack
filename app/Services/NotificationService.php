<?php

namespace App\Services;

use App\Enums\ProfessionalStatus;
use App\Events\AppNotificationCreated;
use App\Jobs\SendPushNotification;
use App\Models\AppNotification;
use App\Models\CareRequest;
use App\Models\DeviceToken;
use App\Models\Profession;
use App\Models\ProfessionalProfile;
use App\Models\Visit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class NotificationService
{
    /**
     * Straight-line perimeter tiers in kilometers, ending with null for the whole city.
     *
     * @var array<int, float|null>
     */
    public const NOTIFICATION_PERIMETER_TIERS_KM = [
        0 => 3.0,
        1 => 5.0,
        2 => 10.0,
        3 => 15.0,
        4 => null,
    ];

    public const CITY_TIER_INDEX = 4;

    public const POST_CITY_CHECK_TIER_INDEX = 5;

    public const ESCALATION_DELAY_MINUTES = Profession::DEFAULT_NORMAL_ESCALATION_MINUTES;

    public const URGENT_ESCALATION_DELAY_MINUTES = Profession::DEFAULT_URGENT_ESCALATION_MINUTES;

    /**
     * Resolve the escalation wait time (in minutes) for a care request based on
     * its urgency (urgent vs normal) and its profession's configured delays.
     */
    public function escalationDelayMinutesForCareRequest(CareRequest $careRequest): int
    {
        $profession = $careRequest->relationLoaded('profession')
            ? $careRequest->profession
            : null;

        if ($profession === null && $careRequest->profession_id) {
            $profession = Profession::find((int) $careRequest->profession_id);
        }

        if ($profession === null && $careRequest->service_id) {
            $professionId = DB::table('profession_service')
                ->where('service_id', (int) $careRequest->service_id)
                ->orderBy('created_at')
                ->orderBy('profession_id')
                ->value('profession_id');

            if ($professionId !== null) {
                $profession = Profession::find((int) $professionId);
            }
        }

        $minutes = $careRequest->urgent
            ? ($profession?->urgent_escalation_minutes ?? self::URGENT_ESCALATION_DELAY_MINUTES)
            : ($profession?->normal_escalation_minutes ?? self::ESCALATION_DELAY_MINUTES);

        return max(1, (int) $minutes);
    }

    /**
     * Create a single in-app notification for a user.
     *
     * @param  array<string, mixed>  $data
     */
    public function notify(
        int $userId,
        string $type,
        string $title,
        string $body,
        array $data = [],
    ): AppNotification {
        $notification = AppNotification::create([
            'user_id' => $userId,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'data' => empty($data) ? null : $data,
        ]);

        $this->broadcastQuietly($notification);
        $this->pushQuietly($notification);

        return $notification;
    }

    /**
     * Create and broadcast identical in-app notifications for multiple users.
     *
     * @param  iterable<int>  $userIds
     * @param  array<string, mixed>  $data
     */
    public function notifyMany(
        iterable $userIds,
        string $type,
        string $title,
        string $body,
        array $data = [],
    ): void {
        $uniqueIds = collect($userIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        if ($uniqueIds->isEmpty()) {
            return;
        }

        foreach ($uniqueIds as $userId) {
            $notification = AppNotification::create([
                'user_id' => $userId,
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'data' => empty($data) ? null : $data,
            ]);
            $this->broadcastQuietly($notification);
            $this->pushQuietly($notification);
        }
    }

    protected function broadcastQuietly(AppNotification $notification): void
    {
        try {
            if (config('broadcasting.default') === 'reverb' && ! empty(config('broadcasting.connections.reverb.key'))) {
                event(new AppNotificationCreated($notification));
            }
        } catch (\Throwable $e) {
            // Never fail the primary API request if the broadcast cannot be queued.
            report($e);
        }
    }

    protected function pushQuietly(AppNotification $notification): void
    {
        if (! FcmClient::isConfigured()) {
            return;
        }

        try {
            DeviceToken::where('user_id', $notification->user_id)
                ->get()
                ->each(fn (DeviceToken $deviceToken) => SendPushNotification::dispatch($notification, $deviceToken));
        } catch (\Throwable $e) {
            // Never fail the primary API request if the push cannot be queued.
            report($e);
        }
    }

    /**
     * Straight-line ("as the crow flies") Haversine distance in kilometers.
     */
    public static function distanceKm(
        float $lat1,
        float $lng1,
        float $lat2,
        float $lng2,
    ): float {
        $earthRadiusKm = 6371.0;

        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        $c = 2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));

        return $earthRadiusKm * $c;
    }

    /**
     * Notify eligible professionals matching a care request using expanding straight-line
     * perimeter tiers: 3 km -> 5 km -> 10 km -> 15 km -> whole city.
     *
     * Empty tiers are skipped immediately. Returns the next tier index to check after
     * ESCALATION_DELAY_MINUTES (including POST_CITY_CHECK_TIER_INDEX after the city tier),
     * or null if no further escalation should be scheduled (e.g. duplicate retry or missing service).
     */
    public function notifyMatchingProfessionalsForCareRequest(
        CareRequest $careRequest,
        int $startTierIndex = 0,
    ): ?int {
        if (! $careRequest->service_id) {
            return null;
        }

        if ($startTierIndex < 0 || $startTierIndex > self::CITY_TIER_INDEX) {
            return null;
        }

        $existingNotifications = AppNotification::query()
            ->where('type', AppNotification::TYPE_NEW_CARE_REQUEST)
            ->where('data->care_request_id', (string) $careRequest->id)
            ->get(['user_id', 'data']);

        // Idempotency guard: if this tier (or a later one) already sent notifications,
        // a job retry must not re-notify or advance prematurely.
        $maxNotifiedTier = $existingNotifications
            ->map(fn (AppNotification $n) => isset($n->data['tier_index']) ? (int) $n->data['tier_index'] : null)
            ->filter(fn (?int $tier) => $tier !== null)
            ->max();

        if ($maxNotifiedTier !== null && $maxNotifiedTier >= $startTierIndex) {
            return null;
        }

        $alreadyNotifiedUserIds = $existingNotifications
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();

        $careRequest->loadMissing(['service', 'address']);

        $reqLat = $careRequest->latitude ?? $careRequest->address?->latitude;
        $reqLng = $careRequest->longitude ?? $careRequest->address?->longitude;
        $hasCoords = $reqLat !== null && $reqLng !== null;
        $reqCity = $this->normalizeCity($careRequest->city ?? $careRequest->address?->city);

        $effectiveStartTier = $hasCoords
            ? $startTierIndex
            : max($startTierIndex, self::CITY_TIER_INDEX);

        $candidates = $this->eligibleProfessionalCandidates($careRequest, $alreadyNotifiedUserIds);

        for ($tier = $effectiveStartTier; $tier <= self::CITY_TIER_INDEX; $tier++) {
            $radiusKm = self::NOTIFICATION_PERIMETER_TIERS_KM[$tier];

            $matchedUserIds = $this->filterProfessionalsForTier(
                $candidates,
                $radiusKm,
                $hasCoords ? (float) $reqLat : null,
                $hasCoords ? (float) $reqLng : null,
                $reqCity,
            );

            if ($matchedUserIds->isNotEmpty()) {
                $this->sendNewCareRequestNotifications($careRequest, $matchedUserIds, $tier, $radiusKm);

                return $tier + 1;
            }
        }

        // No newly eligible professionals were found in any remaining tier through whole city.
        // Schedule the post-city check so the client is notified if no offers arrive after 5 minutes.
        return self::POST_CITY_CHECK_TIER_INDEX;
    }

    /**
     * Notify the client when the whole-city tier was reached and still no offers arrived.
     * Safe to retry: will only notify the client once per care request.
     */
    public function notifyClientNoOffersForCareRequest(CareRequest $careRequest): void
    {
        $alreadyNotified = AppNotification::query()
            ->where('type', AppNotification::TYPE_CARE_REQUEST_NO_OFFERS)
            ->where('user_id', (int) $careRequest->user_id)
            ->where('data->care_request_id', (string) $careRequest->id)
            ->exists();

        if ($alreadyNotified) {
            return;
        }

        $careRequest->loadMissing(['service', 'address']);

        $serviceName = $careRequest->service?->name ?? 'Soin à domicile';
        $city = $careRequest->city ?? $careRequest->address?->city;

        $this->notify(
            (int) $careRequest->user_id,
            AppNotification::TYPE_CARE_REQUEST_NO_OFFERS,
            'Aucune offre reçue',
            "Aucun professionnel n'a encore envoyé d'offre pour {$serviceName}. Votre demande reste visible dans toute la ville.",
            [
                'care_request_id' => $careRequest->id,
                'reference' => $careRequest->reference,
                'service_name' => $serviceName,
                'city' => $city,
            ],
        );
    }

    /**
     * Query eligible, unnotified professional profiles for a care request.
     *
     * @param  array<int, int>  $alreadyNotifiedUserIds
     * @return Collection<int, ProfessionalProfile>
     */
    protected function eligibleProfessionalCandidates(
        CareRequest $careRequest,
        array $alreadyNotifiedUserIds,
    ): Collection {
        $serviceId = (int) $careRequest->service_id;

        $professionIdsForService = DB::table('profession_service')
            ->where('service_id', $serviceId)
            ->pluck('profession_id');

        // Pending profile changes do not suspend an already validated professional.
        $query = ProfessionalProfile::query()
            ->select(['id', 'user_id', 'city', 'last_latitude', 'last_longitude'])
            ->whereIn('status', [ProfessionalStatus::Validated, ProfessionalStatus::PendingChanges])
            ->where('is_available', true)
            ->where('user_id', '!=', (int) $careRequest->user_id)
            ->withActiveSubscription()
            ->where(function ($q) use ($serviceId, $professionIdsForService) {
                $q->whereHas('services', fn ($sq) => $sq->where('services.id', $serviceId));
                if ($professionIdsForService->isNotEmpty()) {
                    $q->orWhere(function ($fallback) use ($professionIdsForService) {
                        $fallback->whereDoesntHave('services')
                            ->whereIn('profession_id', $professionIdsForService);
                    });
                }
            })
            ->whereNotIn(
                'user_id',
                Visit::query()
                    ->where('status', Visit::STATUS_IN_PROGRESS)
                    ->select('professional_id'),
            );

        if ($alreadyNotifiedUserIds !== []) {
            $query->whereNotIn('user_id', $alreadyNotifiedUserIds);
        }

        return $query->get();
    }

    /**
     * Filter unnotified eligible professionals for a specific perimeter tier.
     *
     * @param  Collection<int, ProfessionalProfile>  $candidates
     * @return Collection<int, int>
     */
    protected function filterProfessionalsForTier(
        Collection $candidates,
        ?float $radiusKm,
        ?float $reqLat,
        ?float $reqLng,
        ?string $reqCity,
    ): Collection {
        if ($radiusKm !== null) {
            if ($reqLat === null || $reqLng === null) {
                return collect();
            }

            return $candidates
                ->filter(function (ProfessionalProfile $pro) use ($reqLat, $reqLng, $radiusKm): bool {
                    if ($pro->last_latitude === null || $pro->last_longitude === null) {
                        return false;
                    }

                    return self::distanceKm(
                        $reqLat,
                        $reqLng,
                        (float) $pro->last_latitude,
                        (float) $pro->last_longitude,
                    ) <= $radiusKm;
                })
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();
        }

        if ($reqCity === null) {
            return collect();
        }

        return $candidates
            ->filter(fn (ProfessionalProfile $pro): bool => $this->normalizeCity($pro->city) === $reqCity)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
    }

    /**
     * Send the new care request notifications for the matched professionals in a tier.
     *
     * @param  Collection<int, int>  $targetUserIds
     */
    protected function sendNewCareRequestNotifications(
        CareRequest $careRequest,
        Collection $targetUserIds,
        int $tierIndex,
        ?float $radiusKm,
    ): void {
        $serviceName = $careRequest->service?->name ?? 'Soin à domicile';
        $city = $careRequest->city ?? $careRequest->address?->city;
        $addressLine = $careRequest->address_line ?? $careRequest->address?->address_line;
        $urgentPrefix = $careRequest->urgent ? 'Demande urgente — ' : '';
        $citySuffix = $city ? " à {$city}" : '';
        $date = $careRequest->date?->format('Y-m-d')
            ?? $careRequest->scheduled_at?->format('Y-m-d');
        $time = $careRequest->time ?? $careRequest->scheduled_at?->format('H:i');

        DB::transaction(fn () => $this->notifyMany(
            $targetUserIds,
            AppNotification::TYPE_NEW_CARE_REQUEST,
            $careRequest->urgent ? 'Nouvelle demande urgente' : 'Nouvelle demande de soin',
            "{$urgentPrefix}{$serviceName}{$citySuffix}. Consultez la demande pour envoyer une offre.",
            [
                'care_request_id' => $careRequest->id,
                'reference' => $careRequest->reference,
                'urgent' => (bool) $careRequest->urgent,
                'service_name' => $serviceName,
                'price' => (float) ($careRequest->service?->base_price ?? 0),
                'city' => $city,
                'address_line' => $addressLine,
                'date' => $date,
                'time' => $time,
                'tier_index' => $tierIndex,
                'perimeter_km' => $radiusKm,
            ],
        ));
    }

    /**
     * Build a privacy-safe summary of the live perimeter search for the patient app radar.
     *
     * Never exposes professional identities or raw GPS coordinates — only anonymized
     * relative distance (rounded to 0.1 km) and bearing angle from the care request.
     *
     * @return array<string, mixed>|null
     */
    public function getSearchStatusForCareRequest(CareRequest $careRequest): ?array
    {
        if (
            $careRequest->assigned_professional_id !== null ||
            ! in_array($careRequest->status, ['pending', 'searching'], true)
        ) {
            return null;
        }

        $careRequest->loadMissing(['address']);

        $notifications = AppNotification::query()
            ->where('type', AppNotification::TYPE_NEW_CARE_REQUEST)
            ->where('data->care_request_id', (string) $careRequest->id)
            ->orderBy('created_at')
            ->get(['user_id', 'data', 'created_at']);

        $noOffersNotified = AppNotification::query()
            ->where('type', AppNotification::TYPE_CARE_REQUEST_NO_OFFERS)
            ->where('user_id', (int) $careRequest->user_id)
            ->where('data->care_request_id', (string) $careRequest->id)
            ->exists();

        $reqLat = $careRequest->latitude ?? $careRequest->address?->latitude;
        $reqLng = $careRequest->longitude ?? $careRequest->address?->longitude;
        $hasCoords = $reqLat !== null && $reqLng !== null;

        $maxTier = $notifications
            ->map(fn (AppNotification $n) => isset($n->data['tier_index']) ? (int) $n->data['tier_index'] : null)
            ->filter(fn (?int $t) => $t !== null)
            ->max();

        $currentTierIndex = $maxTier ?? ($hasCoords ? 0 : self::CITY_TIER_INDEX);
        $currentPerimeterKm = self::NOTIFICATION_PERIMETER_TIERS_KM[$currentTierIndex] ?? null;

        $notifiedUserIds = $notifications
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $tierByUserId = [];
        foreach ($notifications as $n) {
            $uid = (int) $n->user_id;
            if (! isset($tierByUserId[$uid])) {
                $tierByUserId[$uid] = isset($n->data['tier_index'])
                    ? (int) $n->data['tier_index']
                    : $currentTierIndex;
            }
        }

        $nearbyMarkers = [];
        if ($notifiedUserIds->isNotEmpty()) {
            $profiles = ProfessionalProfile::query()
                ->whereIn('user_id', $notifiedUserIds)
                ->get(['user_id', 'last_latitude', 'last_longitude']);

            foreach ($profiles->take(10) as $index => $profile) {
                $proTier = $tierByUserId[(int) $profile->user_id] ?? $currentTierIndex;
                $distanceKm = null;
                $bearingDeg = (($index * 137) + ((int) $profile->user_id * 29)) % 360;

                if (
                    $hasCoords &&
                    $profile->last_latitude !== null &&
                    $profile->last_longitude !== null
                ) {
                    $distanceKm = round(
                        self::distanceKm(
                            (float) $reqLat,
                            (float) $reqLng,
                            (float) $profile->last_latitude,
                            (float) $profile->last_longitude,
                        ),
                        1,
                    );
                    $bearingDeg = self::bearingDegrees(
                        (float) $reqLat,
                        (float) $reqLng,
                        (float) $profile->last_latitude,
                        (float) $profile->last_longitude,
                    );
                }

                $nearbyMarkers[] = [
                    'distance_km' => $distanceKm,
                    'bearing_deg' => $bearingDeg,
                    'tier_index' => $proTier,
                ];
            }
        }

        $delayMinutes = $this->escalationDelayMinutesForCareRequest($careRequest);
        $latestNotificationAt = $notifications->last()?->created_at;
        $nextExpansionAt = null;
        if (! $noOffersNotified) {
            $referenceTime = $latestNotificationAt ?? $careRequest->created_at;
            if ($referenceTime !== null) {
                $candidate = $referenceTime->copy()->addMinutes($delayMinutes);
                if ($candidate->isFuture()) {
                    $nextExpansionAt = $candidate->toIso8601String();
                }
            }
        }

        return [
            'current_tier_index' => $currentTierIndex,
            'current_perimeter_km' => $currentPerimeterKm,
            'is_whole_city' => $currentPerimeterKm === null,
            'notified_professionals_count' => $notifiedUserIds->count(),
            'escalation_delay_minutes' => $delayMinutes,
            'next_expansion_at' => $nextExpansionAt,
            'no_offers_notified' => $noOffersNotified,
            'tiers_km' => [3, 5, 10, 15],
            'nearby_markers' => $nearbyMarkers,
        ];
    }

    /**
     * Initial compass bearing in degrees [0, 360) from point 1 to point 2.
     */
    protected static function bearingDegrees(
        float $lat1,
        float $lng1,
        float $lat2,
        float $lng2,
    ): int {
        $phi1 = deg2rad($lat1);
        $phi2 = deg2rad($lat2);
        $dLambda = deg2rad($lng2 - $lng1);

        $y = sin($dLambda) * cos($phi2);
        $x = cos($phi1) * sin($phi2) - sin($phi1) * cos($phi2) * cos($dLambda);

        $theta = atan2($y, $x);

        return (int) round(fmod(rad2deg($theta) + 360.0, 360.0)) % 360;
    }

    protected function normalizeCity(?string $city): ?string
    {
        if ($city === null) {
            return null;
        }

        $normalized = mb_strtolower(trim($city));

        return $normalized === '' ? null : $normalized;
    }
}
