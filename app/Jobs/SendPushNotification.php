<?php

namespace App\Jobs;

use App\Models\AppNotification;
use App\Models\DeviceToken;
use App\Services\FcmClient;
use App\Services\PushNotificationText;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends one notification to one device, so a retry never reaches a device twice.
 */
class SendPushNotification implements ShouldQueue
{
    use Queueable;

    /** Must match the channel created by MainActivity in both Android apps. */
    public const ANDROID_CHANNEL = 'clinigoo_alerts';

    /** An older push is no longer worth an alert; the stored notification remains available. */
    public const MAX_AGE_SECONDS = 3600;

    public int $tries = 3;

    public int $timeout = 30;

    /** @var array<int, int> */
    public array $backoff = [10, 60];

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public AppNotification $notification,
        public DeviceToken $deviceToken,
    ) {
        $this->afterCommit();
    }

    public function handle(FcmClient $fcm): void
    {
        $notification = $this->notification;

        if (
            $notification->read_at !== null
            // The device may have been handed to another account since the job was queued.
            || $this->deviceToken->user_id !== $notification->user_id
            || $notification->created_at?->lt(now()->subSeconds(self::MAX_AGE_SECONDS))
        ) {
            return;
        }

        if (! $fcm->send($this->message())) {
            $this->deviceToken->delete();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function message(): array
    {
        $notification = $this->notification;
        $visitId = $notification->data['visit_id'] ?? null;

        $android = [
            'channel_id' => self::ANDROID_CHANNEL,
            // Messages of one chat replace each other instead of piling up.
            'tag' => $notification->type === AppNotification::TYPE_MESSAGE && $visitId !== null
                ? "chat-{$visitId}"
                : "notification-{$notification->id}",
        ];

        return [
            'token' => $this->deviceToken->token,
            'notification' => PushNotificationText::for($notification, $this->deviceToken->locale),
            'data' => array_map(strval(...), array_filter([
                'notification_id' => $notification->id,
                'user_id' => $notification->user_id,
                'type' => $notification->type,
                'care_request_id' => $notification->data['care_request_id'] ?? null,
                'visit_id' => $visitId,
            ], fn (mixed $value): bool => $value !== null)),
            'android' => [
                'priority' => 'HIGH',
                'ttl' => self::MAX_AGE_SECONDS.'s',
                'notification' => $android,
            ],
        ];
    }
}
