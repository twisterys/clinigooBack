<?php

namespace App\Jobs;

use App\Models\CareRequest;
use App\Models\CareRequestOffer;
use App\Services\NotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class NotifyMatchingProfessionals implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [5, 30];

    public function __construct(
        public int $careRequestId,
        public int $tierIndex = 0,
    ) {}

    public function handle(NotificationService $notificationService): void
    {
        $careRequest = CareRequest::find($this->careRequestId);

        if (
            $careRequest === null ||
            $careRequest->assigned_professional_id !== null ||
            ! in_array($careRequest->status, ['pending', 'searching'], true)
        ) {
            return;
        }

        $hasActiveOffer = $careRequest->offers()
            ->whereIn('status', [
                CareRequestOffer::STATUS_PENDING,
                CareRequestOffer::STATUS_ACCEPTED,
            ])
            ->exists();

        if ($hasActiveOffer) {
            return;
        }

        if ($this->tierIndex >= NotificationService::POST_CITY_CHECK_TIER_INDEX) {
            $notificationService->notifyClientNoOffersForCareRequest($careRequest);

            return;
        }

        $nextTierIndex = $notificationService->notifyMatchingProfessionalsForCareRequest(
            $careRequest,
            $this->tierIndex,
        );

        if ($nextTierIndex !== null) {
            $delayMinutes = $notificationService->escalationDelayMinutesForCareRequest($careRequest);
            self::dispatch($careRequest->id, $nextTierIndex)
                ->delay(now()->addMinutes($delayMinutes));
        }
    }
}
