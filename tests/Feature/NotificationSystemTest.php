<?php

use App\Events\AppNotificationCreated;
use App\Jobs\NotifyMatchingProfessionals;
use App\Models\Address;
use App\Models\AppNotification;
use App\Models\Beneficiary;
use App\Models\CareRequest;
use App\Models\CareRequestOffer;
use App\Models\Profession;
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

function notificationProfessional(
    Service $service,
    string $state = 'validated',
    ?array $subscription = [],
    array $profileAttributes = [],
): User {
    $profile = ProfessionalProfile::factory()->{$state}()->create($profileAttributes);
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

test('new care requests only notify eligible professionals within the 3 km perimeter first', function () {
    Queue::fake([NotifyMatchingProfessionals::class]);
    $this->freezeTime();

    // Base point in Casablanca (33.5731, -7.5898). ~0.009 deg lat ≈ 1 km.
    $baseLat = 33.5731;
    $baseLng = -7.5898;
    $near = ['last_latitude' => $baseLat + 0.01, 'last_longitude' => $baseLng, 'city' => 'Casablanca']; // ~1.1 km

    $service = Service::factory()->create();
    $subscribed = notificationProfessional($service, profileAttributes: $near);
    $pendingChanges = notificationProfessional($service, 'pendingChanges', profileAttributes: [...$near, 'is_available' => true]);
    notificationProfessional($service, profileAttributes: [...$near, 'is_available' => false]);
    notificationProfessional($service, subscription: null, profileAttributes: $near);
    notificationProfessional($service, subscription: ['expires_at' => now()->subDay()], profileAttributes: $near);
    notificationProfessional($service, 'pending', profileAttributes: [...$near, 'is_available' => true]);
    notificationProfessional(Service::factory()->create(), profileAttributes: $near);

    // Pro with an active in_progress visit must be excluded
    $busyPro = notificationProfessional($service, profileAttributes: $near);
    $otherRequest = notificationCareRequest(['service_id' => $service->id]);
    notificationVisit($otherRequest, $busyPro, Visit::STATUS_IN_PROGRESS);

    // Pro at ~4.5 km (outside 3 km, inside 5 km) must NOT be notified yet
    $farPro = notificationProfessional($service, profileAttributes: [
        'last_latitude' => $baseLat + 0.04,
        'last_longitude' => $baseLng,
        'city' => 'Casablanca',
    ]);

    $careRequest = notificationCareRequest([
        'service_id' => $service->id,
        'latitude' => $baseLat,
        'longitude' => $baseLng,
        'city' => 'Casablanca',
    ]);

    (new NotifyMatchingProfessionals($careRequest->id))->handle(app(NotificationService::class));

    expect(notifiedUserIds(AppNotification::TYPE_NEW_CARE_REQUEST))->toBe([$subscribed->id, $pendingChanges->id])
        ->and(notifiedUserIds(AppNotification::TYPE_NEW_CARE_REQUEST))->not->toContain($farPro->id)
        ->and(AppNotification::first()->data)->not->toHaveKey('patient_name')
        ->and(AppNotification::first()->data['perimeter_km'])->toBe(3);

    Queue::assertPushed(NotifyMatchingProfessionals::class, function (NotifyMatchingProfessionals $job) use ($careRequest): bool {
        return $job->careRequestId === $careRequest->id
            && $job->tierIndex === 1
            && $job->delay !== null
            && abs($job->delay->diffInMinutes(now()->addMinutes(5), false)) <= 1;
    });
});

test('retrying the new care request job does not notify professionals twice or expand prematurely', function () {
    Queue::fake([NotifyMatchingProfessionals::class]);

    $baseLat = 33.5731;
    $baseLng = -7.5898;
    $service = Service::factory()->create();
    $nearPro = notificationProfessional($service, profileAttributes: [
        'last_latitude' => $baseLat + 0.01, // ~1.1 km
        'last_longitude' => $baseLng,
        'city' => 'Casablanca',
    ]);
    $midPro = notificationProfessional($service, profileAttributes: [
        'last_latitude' => $baseLat + 0.04, // ~4.4 km
        'last_longitude' => $baseLng,
        'city' => 'Casablanca',
    ]);
    $careRequest = notificationCareRequest([
        'service_id' => $service->id,
        'latitude' => $baseLat,
        'longitude' => $baseLng,
        'city' => 'Casablanca',
    ]);

    (new NotifyMatchingProfessionals($careRequest->id, 0))->handle(app(NotificationService::class));
    (new NotifyMatchingProfessionals($careRequest->id, 0))->handle(app(NotificationService::class));

    expect(notifiedUserIds(AppNotification::TYPE_NEW_CARE_REQUEST))->toBe([$nearPro->id])
        ->and(notifiedUserIds(AppNotification::TYPE_NEW_CARE_REQUEST))->not->toContain($midPro->id);

    Queue::assertPushed(NotifyMatchingProfessionals::class, 1);
});

test('empty perimeter tiers are skipped immediately until matching professionals are found', function () {
    Queue::fake([NotifyMatchingProfessionals::class]);

    $baseLat = 33.5731;
    $baseLng = -7.5898;
    $service = Service::factory()->create();

    // No pros in 3 km or 5 km; one pro at ~8.9 km (inside 10 km tier = index 2)
    $proAt9Km = notificationProfessional($service, profileAttributes: [
        'last_latitude' => $baseLat + 0.08,
        'last_longitude' => $baseLng,
        'city' => 'Casablanca',
    ]);
    // Another pro at ~13.3 km (inside 15 km tier = index 3)
    $proAt13Km = notificationProfessional($service, profileAttributes: [
        'last_latitude' => $baseLat + 0.12,
        'last_longitude' => $baseLng,
        'city' => 'Casablanca',
    ]);

    $careRequest = notificationCareRequest([
        'service_id' => $service->id,
        'latitude' => $baseLat,
        'longitude' => $baseLng,
        'city' => 'Casablanca',
    ]);

    (new NotifyMatchingProfessionals($careRequest->id, 0))->handle(app(NotificationService::class));

    expect(notifiedUserIds(AppNotification::TYPE_NEW_CARE_REQUEST))->toBe([$proAt9Km->id])
        ->and(notifiedUserIds(AppNotification::TYPE_NEW_CARE_REQUEST))->not->toContain($proAt13Km->id)
        ->and(AppNotification::first()->data['perimeter_km'])->toBe(10)
        ->and(AppNotification::first()->data['tier_index'])->toBe(2);

    Queue::assertPushed(NotifyMatchingProfessionals::class, fn (NotifyMatchingProfessionals $job) => $job->careRequestId === $careRequest->id && $job->tierIndex === 3);
});

test('escalation expands across 3, 5, 10, 15 km, whole city, and notifies client after 5 minutes with no offers', function () {
    Queue::fake([NotifyMatchingProfessionals::class]);

    $baseLat = 33.5731;
    $baseLng = -7.5898;
    $service = Service::factory()->create();

    $pro3 = notificationProfessional($service, profileAttributes: ['last_latitude' => $baseLat + 0.01, 'last_longitude' => $baseLng, 'city' => 'Casablanca']);  // ~1.1 km
    $pro5 = notificationProfessional($service, profileAttributes: ['last_latitude' => $baseLat + 0.04, 'last_longitude' => $baseLng, 'city' => 'Casablanca']);  // ~4.4 km
    $pro10 = notificationProfessional($service, profileAttributes: ['last_latitude' => $baseLat + 0.08, 'last_longitude' => $baseLng, 'city' => 'Casablanca']); // ~8.9 km
    $pro15 = notificationProfessional($service, profileAttributes: ['last_latitude' => $baseLat + 0.12, 'last_longitude' => $baseLng, 'city' => 'Casablanca']); // ~13.3 km
    $proCityNoGps = notificationProfessional($service, profileAttributes: ['last_latitude' => null, 'last_longitude' => null, 'city' => '  casablanca ']);
    $proOtherCity = notificationProfessional($service, profileAttributes: ['last_latitude' => null, 'last_longitude' => null, 'city' => 'Rabat']);

    $careRequest = notificationCareRequest([
        'service_id' => $service->id,
        'latitude' => $baseLat,
        'longitude' => $baseLng,
        'city' => 'Casablanca',
    ]);

    $serviceInstance = app(NotificationService::class);

    // Tier 0 (3 km)
    (new NotifyMatchingProfessionals($careRequest->id, 0))->handle($serviceInstance);
    expect(notifiedUserIds(AppNotification::TYPE_NEW_CARE_REQUEST))->toBe([$pro3->id]);

    // Tier 1 (5 km)
    (new NotifyMatchingProfessionals($careRequest->id, 1))->handle($serviceInstance);
    expect(notifiedUserIds(AppNotification::TYPE_NEW_CARE_REQUEST))->toEqualCanonicalizing([$pro3->id, $pro5->id]);

    // Tier 2 (10 km)
    (new NotifyMatchingProfessionals($careRequest->id, 2))->handle($serviceInstance);
    expect(notifiedUserIds(AppNotification::TYPE_NEW_CARE_REQUEST))->toEqualCanonicalizing([$pro3->id, $pro5->id, $pro10->id]);

    // Tier 3 (15 km)
    (new NotifyMatchingProfessionals($careRequest->id, 3))->handle($serviceInstance);
    expect(notifiedUserIds(AppNotification::TYPE_NEW_CARE_REQUEST))->toEqualCanonicalizing([$pro3->id, $pro5->id, $pro10->id, $pro15->id]);

    // Tier 4 (whole city) includes pros without GPS in the same city, excludes other cities
    (new NotifyMatchingProfessionals($careRequest->id, 4))->handle($serviceInstance);
    expect(notifiedUserIds(AppNotification::TYPE_NEW_CARE_REQUEST))
        ->toEqualCanonicalizing([$pro3->id, $pro5->id, $pro10->id, $pro15->id, $proCityNoGps->id])
        ->not->toContain($proOtherCity->id)
        ->and(AppNotification::where('type', AppNotification::TYPE_NEW_CARE_REQUEST)->count())->toBe(5);

    // Tier 5 (5 min after whole city, still no offers) -> notifies client once
    (new NotifyMatchingProfessionals($careRequest->id, 5))->handle($serviceInstance);
    (new NotifyMatchingProfessionals($careRequest->id, 5))->handle($serviceInstance);

    expect(notifiedUserIds(AppNotification::TYPE_CARE_REQUEST_NO_OFFERS))->toBe([$careRequest->user_id]);
});

test('escalation stops as soon as a pending offer is received', function () {
    Queue::fake([NotifyMatchingProfessionals::class]);

    $baseLat = 33.5731;
    $baseLng = -7.5898;
    $service = Service::factory()->create();

    $pro3 = notificationProfessional($service, profileAttributes: ['last_latitude' => $baseLat + 0.01, 'last_longitude' => $baseLng, 'city' => 'Casablanca']);
    $pro5 = notificationProfessional($service, profileAttributes: ['last_latitude' => $baseLat + 0.04, 'last_longitude' => $baseLng, 'city' => 'Casablanca']);

    $careRequest = notificationCareRequest([
        'service_id' => $service->id,
        'latitude' => $baseLat,
        'longitude' => $baseLng,
        'city' => 'Casablanca',
    ]);

    $serviceInstance = app(NotificationService::class);
    (new NotifyMatchingProfessionals($careRequest->id, 0))->handle($serviceInstance);

    // Pro submits an offer before 5 minutes elapse
    notificationOffer($careRequest, $pro3, CareRequestOffer::STATUS_PENDING);

    // Tier 1 runs 5 minutes later -> should stop and NOT notify $pro5
    (new NotifyMatchingProfessionals($careRequest->id, 1))->handle($serviceInstance);

    expect(notifiedUserIds(AppNotification::TYPE_NEW_CARE_REQUEST))->toBe([$pro3->id])
        ->and(notifiedUserIds(AppNotification::TYPE_NEW_CARE_REQUEST))->not->toContain($pro5->id);
});

test('care request without coordinates jumps directly to whole city tier', function () {
    Queue::fake([NotifyMatchingProfessionals::class]);

    $service = Service::factory()->create();
    $sameCityPro = notificationProfessional($service, profileAttributes: ['last_latitude' => null, 'last_longitude' => null, 'city' => 'Marrakech']);
    $otherCityPro = notificationProfessional($service, profileAttributes: ['last_latitude' => 33.5731, 'last_longitude' => -7.5898, 'city' => 'Casablanca']);

    $patient = User::factory()->patient()->create();
    $address = Address::factory()->create([
        'user_id' => $patient->id,
        'city' => 'Marrakech',
        'latitude' => null,
        'longitude' => null,
    ]);
    $careRequest = CareRequest::factory()->create([
        'user_id' => $patient->id,
        'beneficiary_id' => Beneficiary::factory()->create(['user_id' => $patient->id])->id,
        'address_id' => $address->id,
        'service_id' => $service->id,
        'city' => 'Marrakech',
        'latitude' => null,
        'longitude' => null,
    ]);

    (new NotifyMatchingProfessionals($careRequest->id, 0))->handle(app(NotificationService::class));

    expect(notifiedUserIds(AppNotification::TYPE_NEW_CARE_REQUEST))->toBe([$sameCityPro->id])
        ->and(notifiedUserIds(AppNotification::TYPE_NEW_CARE_REQUEST))->not->toContain($otherCityPro->id);

    Queue::assertPushed(NotifyMatchingProfessionals::class, fn (NotifyMatchingProfessionals $job) => $job->careRequestId === $careRequest->id && $job->tierIndex === NotificationService::POST_CITY_CHECK_TIER_INDEX);
});

test('care request show endpoint returns privacy-safe radar search_status while searching', function () {
    Queue::fake([NotifyMatchingProfessionals::class]);

    $baseLat = 33.5731;
    $baseLng = -7.5898;
    $service = Service::factory()->create();

    notificationProfessional($service, profileAttributes: [
        'last_latitude' => $baseLat + 0.015, // ~1.7 km north
        'last_longitude' => $baseLng,
        'city' => 'Casablanca',
    ]);

    $careRequest = notificationCareRequest([
        'service_id' => $service->id,
        'latitude' => $baseLat,
        'longitude' => $baseLng,
        'city' => 'Casablanca',
    ]);

    (new NotifyMatchingProfessionals($careRequest->id, 0))->handle(app(NotificationService::class));

    $response = $this->getJson("/api/care-requests/{$careRequest->id}", notificationHeaders($careRequest->user))
        ->assertOk();

    $searchStatus = $response->json('search_status');

    expect($searchStatus)->toBeArray()
        ->and($searchStatus['current_tier_index'])->toBe(0)
        ->and($searchStatus['current_perimeter_km'])->toBe(3)
        ->and($searchStatus['is_whole_city'])->toBeFalse()
        ->and($searchStatus['notified_professionals_count'])->toBe(1)
        ->and($searchStatus['no_offers_notified'])->toBeFalse()
        ->and($searchStatus['nearby_markers'])->toHaveCount(1)
        ->and($searchStatus['nearby_markers'][0])->toHaveKeys(['distance_km', 'bearing_deg', 'tier_index'])
        ->and($searchStatus['nearby_markers'][0])->not->toHaveKey('user_id')
        ->and($searchStatus['nearby_markers'][0])->not->toHaveKey('last_latitude');
});

test('urgent care requests default to 2 min escalation delay and normal to 5 min', function () {
    Queue::fake([NotifyMatchingProfessionals::class]);
    $this->freezeTime();

    $baseLat = 33.5731;
    $baseLng = -7.5898;
    $service = Service::factory()->create();
    notificationProfessional($service, profileAttributes: [
        'last_latitude' => $baseLat + 0.01,
        'last_longitude' => $baseLng,
        'city' => 'Casablanca',
    ]);

    $urgentRequest = notificationCareRequest([
        'service_id' => $service->id,
        'urgent' => true,
        'latitude' => $baseLat,
        'longitude' => $baseLng,
        'city' => 'Casablanca',
    ]);

    (new NotifyMatchingProfessionals($urgentRequest->id, 0))->handle(app(NotificationService::class));

    Queue::assertPushed(NotifyMatchingProfessionals::class, function (NotifyMatchingProfessionals $job) use ($urgentRequest): bool {
        return $job->careRequestId === $urgentRequest->id
            && $job->tierIndex === 1
            && $job->delay !== null
            && (int) round(now()->diffInSeconds($job->delay, false) / 60) === 2;
    });
});

test('admin can configure escalation delays per profession and notifications use them', function () {
    Queue::fake([NotifyMatchingProfessionals::class]);
    $this->freezeTime();

    $admin = User::factory()->admin()->create();
    $headers = notificationHeaders($admin, 'admin');

    $this->putJson('/api/admin/professions/infirmiere/escalation-delays', [
        'normal_escalation_minutes' => 8,
        'urgent_escalation_minutes' => 1,
    ], $headers)
        ->assertOk()
        ->assertJsonPath('normal_escalation_minutes', 8)
        ->assertJsonPath('urgent_escalation_minutes', 1);

    // Validation bounds check
    $this->putJson('/api/admin/professions/infirmiere/escalation-delays', [
        'normal_escalation_minutes' => 0,
        'urgent_escalation_minutes' => 200,
    ], $headers)->assertStatus(422);

    $profession = Profession::where('slug', 'infirmiere')->firstOrFail();
    $service = Service::factory()->create();
    $baseLat = 33.5731;
    $baseLng = -7.5898;
    notificationProfessional($service, profileAttributes: [
        'last_latitude' => $baseLat + 0.01,
        'last_longitude' => $baseLng,
        'city' => 'Casablanca',
    ]);

    $normalRequest = notificationCareRequest([
        'service_id' => $service->id,
        'profession_id' => $profession->id,
        'urgent' => false,
        'latitude' => $baseLat,
        'longitude' => $baseLng,
        'city' => 'Casablanca',
    ]);

    $urgentRequest = notificationCareRequest([
        'service_id' => $service->id,
        'profession_id' => $profession->id,
        'urgent' => true,
        'latitude' => $baseLat,
        'longitude' => $baseLng,
        'city' => 'Casablanca',
    ]);

    $svc = app(NotificationService::class);
    (new NotifyMatchingProfessionals($normalRequest->id, 0))->handle($svc);
    (new NotifyMatchingProfessionals($urgentRequest->id, 0))->handle($svc);

    Queue::assertPushed(NotifyMatchingProfessionals::class, function (NotifyMatchingProfessionals $job) use ($normalRequest): bool {
        return $job->careRequestId === $normalRequest->id
            && $job->delay !== null
            && (int) round(now()->diffInSeconds($job->delay, false) / 60) === 8;
    });

    Queue::assertPushed(NotifyMatchingProfessionals::class, function (NotifyMatchingProfessionals $job) use ($urgentRequest): bool {
        return $job->careRequestId === $urgentRequest->id
            && $job->delay !== null
            && (int) round(now()->diffInSeconds($job->delay, false) / 60) === 1;
    });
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
