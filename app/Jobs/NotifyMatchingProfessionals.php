<?php

namespace App\Jobs;

use App\Models\CareRequest;
use App\Services\NotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class NotifyMatchingProfessionals implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [5, 30];

    public function __construct(public int $careRequestId) {}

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

        $notificationService->notifyMatchingProfessionalsForCareRequest($careRequest);
    }
}
