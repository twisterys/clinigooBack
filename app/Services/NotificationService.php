<?php

namespace App\Services;

use App\Enums\ProfessionalStatus;
use App\Events\AppNotificationCreated;
use App\Jobs\SendPushNotification;
use App\Models\AppNotification;
use App\Models\CareRequest;
use App\Models\DeviceToken;
use App\Models\ProfessionalProfile;
use Illuminate\Support\Facades\DB;

class NotificationService
{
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
     * Notify subscribed professionals whose services match a newly created care request.
     * Safe to retry: professionals already notified about this request are skipped.
     */
    public function notifyMatchingProfessionalsForCareRequest(CareRequest $careRequest): void
    {
        if (! $careRequest->service_id) {
            return;
        }

        $serviceId = (int) $careRequest->service_id;

        // Pending profile changes do not suspend an already validated professional.
        $eligibleProfessionals = fn () => ProfessionalProfile::query()
            ->whereIn('status', [ProfessionalStatus::Validated, ProfessionalStatus::PendingChanges])
            ->withActiveSubscription();

        // Professionals explicitly linked to this service
        $explicitProUserIds = $eligibleProfessionals()
            ->whereHas('services', fn ($q) => $q->where('services.id', $serviceId))
            ->pluck('user_id');

        // Professionals with no explicit services whose profession includes this service
        $professionIdsForService = DB::table('profession_service')
            ->where('service_id', $serviceId)
            ->pluck('profession_id');

        $fallbackProUserIds = $professionIdsForService->isEmpty()
            ? collect()
            : $eligibleProfessionals()
                ->whereDoesntHave('services')
                ->whereIn('profession_id', $professionIdsForService)
                ->pluck('user_id');

        $alreadyNotifiedUserIds = AppNotification::query()
            ->where('type', AppNotification::TYPE_NEW_CARE_REQUEST)
            ->where('data->care_request_id', (string) $careRequest->id)
            ->pluck('user_id');

        $targetUserIds = $explicitProUserIds
            ->merge($fallbackProUserIds)
            ->unique()
            ->reject(fn ($id) => (int) $id === (int) $careRequest->user_id)
            ->diff($alreadyNotifiedUserIds)
            ->values();

        if ($targetUserIds->isEmpty()) {
            return;
        }

        $careRequest->loadMissing(['service', 'address']);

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
            ],
        ));
    }
}
