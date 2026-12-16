<?php

use App\Events\AppNotificationCreated;
use App\Jobs\NotifyMatchingProfessionals;
use App\Models\Address;
use App\Models\AppNotification;
use App\Models\Beneficiary;
use App\Models\CareRequest;
use App\Models\CareRequestOffer;
use App\Models\ProfessionalProfile;
use App\Models\ProfessionalSubscription;
use App\Models\Service;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\Visit;
use App\Services\NotificationService;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;

function notificationCareRequest(array $attributes = []): CareRequest
{
    $patient = User::factory()->patient()->create();

    return CareRequest::factory()->create([
        'user_id' => $patient->id,
        'beneficiary_id' => Beneficiary::factory()->create(['user_id' => $patient->id])->id,
        'address_id' => Address::factory()->create(['user_id' => $patient->id])->id,
        ...$attributes,
    ]);
}

function notificationProfessional(Service $service, string $state = 'validated', ?array $subscription = []): User
{
    $profile = ProfessionalProfile::factory()->{$state}()->create();
    $profile->services()->attach($service);

    if ($subscription !== null) {
        $plan = SubscriptionPlan::query()->first() ?? SubscriptionPlan::create([
            'name' => 'Pro', 'slug' => 'pro', 'price_month' => 100, 'price_3_months' => 250, 'price_year' => 900,
        ]);
        ProfessionalSubscription::create([
            'professional_profile_id' => $profile->id,
            'subscription_plan_id' => $plan->id,
            'status' => ProfessionalSubscription::STATUS_ACTIVE,
            'starts_at' => now()->subMonth(),
            'expires_at' => now()->addMonth(),
            ...$subscription,
        ]);
    }

    return $profile->user;
}

function notificationOffer(CareRequest $careRequest, User $professional, string $status = CareRequestOffer::STATUS_PENDING): CareRequestOffer
{
    return CareRequestOffer::create([
        'care_request_id' => $careRequest->id,
        'professional_id' => $professional->id,
        'proposed_price' => 200,
        'status' => $status,
    ]);
}

function notificationVisit(CareRequest $careRequest, User $professional, string $status = Visit::STATUS_SCHEDULED): Visit
{
    return Visit::create([
        'care_request_id' => $careRequest->id,
        'professional_id' => $professional->id,
        'patient_id' => $careRequest->user_id,
        'service_id' => $careRequest->service_id,
        'price' => 200,
        'status' => $status,
    ]);
}

function notificationHeaders(User $user, string $guard = 'api'): array
{
    return ['Authorization' => 'Bearer '.Auth::guard($guard)->login($user)];
}

function notifiedUserIds(string $type): array
{
    return AppNotification::where('type', $type)->orderBy('user_id')->pluck('user_id')->all();
}

test('new care requests only notify professionals who may open them', function () {
    $service = Service::factory()->create();
    $subscribed = notificationProfessional($service);
    $pendingChanges = notificationProfessional($service, 'pendingChanges');
    notificationProfessional($service, subscription: null);
    notificationProfessional($service, subscription: ['expires_at' => now()->subDay()]);
    notificationProfessional($service, 'pending');
    notificationProfessional(Service::factory()->create());
    $careRequest = notificationCareRequest(['service_id' => $service->id]);

    NotifyMatchingProfessionals::dispatchSync($careRequest->id);

    expect(notifiedUserIds(AppNotification::TYPE_NEW_CARE_REQUEST))->toBe([$subscribed->id, $pendingChanges->id])
        ->and(AppNotification::first()->data)->not->toHaveKey('patient_name');
});

test('retrying the new care request job does not notify professionals twice', function () {
    $service = Service::factory()->create();
    $professional = notificationProfessional($service);
    $careRequest = notificationCareRequest(['service_id' => $service->id]);

    NotifyMatchingProfessionals::dispatchSync($careRequest->id);
    NotifyMatchingProfessionals::dispatchSync($careRequest->id);

    expect(notifiedUserIds(AppNotification::TYPE_NEW_CARE_REQUEST))->toBe([$professional->id]);
});

test('a care request cancelled before the job runs notifies nobody', function () {
    $service = Service::factory()->create();
    notificationProfessional($service);
    $careRequest = notificationCareRequest(['service_id' => $service->id, 'status' => 'cancelled']);

    NotifyMatchingProfessionals::dispatchSync($careRequest->id);

    expect(AppNotification::count())->toBe(0);
});

test('live notifications are queued instead of being sent during the request', function () {
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key']);
    $user = User::factory()->patient()->create();
    Queue::fake([BroadcastEvent::class]);

    app(NotificationService::class)->notify($user->id, AppNotification::TYPE_MESSAGE, 'Titre', 'Texte');

    Queue::assertPushedOn('broadcasts', BroadcastEvent::class);
});

test('live notifications become stale after one minute', function () {
    $this->freezeTime();
    $event = new AppNotificationCreated(AppNotification::factory()->create());

    expect($event->isStale())->toBeFalse();
    $this->travel(61)->seconds();
    expect($event->isStale())->toBeTrue();
});

test('accepting an offer tells the winner and the professionals who were not selected', function () {
    $service = Service::factory()->create();
    $careRequest = notificationCareRequest(['service_id' => $service->id]);
    [$winner, $loser, $refused] = User::factory()->professional()->count(3)->create()->all();
    $offer = notificationOffer($careRequest, $winner);
    notificationOffer($careRequest, $loser);
    notificationOffer($careRequest, $refused, CareRequestOffer::STATUS_REFUSED);

    $this->postJson("/api/care-requests/{$careRequest->id}/offers/{$offer->id}/accept", [], notificationHeaders($careRequest->user))
        ->assertOk();

    expect(notifiedUserIds(AppNotification::TYPE_OFFER_ACCEPTED))->toBe([$winner->id])
        ->and(notifiedUserIds(AppNotification::TYPE_OFFER_NOT_SELECTED))->toBe([$loser->id]);
});

test('an admin cancellation notifies the patient and names the Clinigoo team', function () {
    $careRequest = notificationCareRequest();
    $professional = User::factory()->professional()->create();
    notificationOffer($careRequest, $professional);
    $headers = notificationHeaders(User::factory()->admin()->create(), 'admin');

    foreach (range(1, 2) as $attempt) {
        $this->putJson("/api/admin/care-requests/{$careRequest->id}/status", ['status' => 'cancelled'], $headers)->assertOk();
    }

    expect(notifiedUserIds(AppNotification::TYPE_CARE_REQUEST_CANCELLED))->toBe([$careRequest->user_id, $professional->id])
        ->and(AppNotification::where('body', 'like', "%l'équipe Clinigoo%")->count())->toBe(2);
});

test('a repeated visit status update succeeds without notifying the patient again', function () {
    $careRequest = notificationCareRequest();
    $professional = notificationProfessional($careRequest->service);
    $visit = notificationVisit($careRequest, $professional, Visit::STATUS_IN_PROGRESS);
    $headers = notificationHeaders($professional);

    foreach (range(1, 2) as $attempt) {
        $this->putJson("/api/professional/visits/{$visit->id}/status", ['status' => 'completed'], $headers)->assertOk();
    }

    expect(notifiedUserIds(AppNotification::TYPE_VISIT_COMPLETED))->toBe([$careRequest->user_id]);
});

test('visits cannot skip steps or be reopened', function (string $from, string $to) {
    $careRequest = notificationCareRequest();
    $professional = notificationProfessional($careRequest->service);
    $visit = notificationVisit($careRequest, $professional, $from);

    $this->putJson("/api/professional/visits/{$visit->id}/status", ['status' => $to], notificationHeaders($professional))
        ->assertStatus(422);

    expect($visit->fresh()->status)->toBe($from)
        ->and(AppNotification::count())->toBe(0);
})->with([
    'completed to cancelled' => ['completed', 'cancelled'],
    'cancelled to in progress' => ['cancelled', 'in_progress'],
    'scheduled to completed' => ['scheduled', 'completed'],
    'in progress to cancelled' => ['in_progress', 'cancelled'],
]);

test('opening a chat marks only its own message notifications as read', function () {
    $careRequest = notificationCareRequest();
    $visit = notificationVisit($careRequest, User::factory()->professional()->create());
    $patient = $careRequest->user;
    $thisChat = AppNotification::factory()->for($patient)->create(['data' => ['visit_id' => $visit->id]]);
    $otherChat = AppNotification::factory()->for($patient)->create(['data' => ['visit_id' => $visit->id + 1]]);
    $otherUser = AppNotification::factory()->create(['data' => ['visit_id' => $visit->id]]);

    $this->getJson("/api/visits/{$visit->id}/messages", notificationHeaders($patient))->assertOk();

    expect($thisChat->fresh()->read_at)->not->toBeNull()
        ->and($otherChat->fresh()->read_at)->toBeNull()
        ->and($otherUser->fresh()->read_at)->toBeNull();
});

test('users cannot mark another user notification as read', function () {
    $notification = AppNotification::factory()->create();

    $this->patchJson("/api/notifications/{$notification->id}", [], notificationHeaders(User::factory()->create()))
        ->assertForbidden();

    expect($notification->fresh()->read_at)->toBeNull();
});

test('pruning removes expired notifications and keeps recent or unread ones', function () {
    $oldRead = AppNotification::factory()->read()->create(['created_at' => now()->subDays(91)]);
    $veryOldUnread = AppNotification::factory()->create(['created_at' => now()->subDays(181)]);
    $oldUnread = AppNotification::factory()->create(['created_at' => now()->subDays(91)]);
    $recentRead = AppNotification::factory()->read()->create();

    $this->artisan('model:prune', ['--model' => [AppNotification::class]])->assertSuccessful();

    expect(AppNotification::orderBy('id')->pluck('id')->all())->toBe([$oldUnread->id, $recentRead->id])
        ->and($oldRead->fresh())->toBeNull()
        ->and($veryOldUnread->fresh())->toBeNull();
});
