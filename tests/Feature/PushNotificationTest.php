<?php

use App\Jobs\SendPushNotification;
use App\Models\AppNotification;
use App\Models\DeviceToken;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function pushHeaders(User $user): array
{
    return ['Authorization' => 'Bearer '.Auth::guard('api')->login($user)];
}

function configureFcm(): void
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $privateKey);

    $path = tempnam(sys_get_temp_dir(), 'fcm');
    file_put_contents($path, json_encode([
        'project_id' => 'clinigoo-test',
        'client_email' => 'push@clinigoo-test.iam.gserviceaccount.com',
        'private_key' => $privateKey,
    ]));

    config(['services.fcm.credentials' => $path]);
}

function fakeFcm(int $status = 200, array $body = ['name' => 'projects/clinigoo-test/messages/1']): void
{
    configureFcm();
    Http::preventStrayRequests();
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'access-token']),
        'fcm.googleapis.com/*' => Http::response($body, $status),
    ]);
}

function sentPush(): array
{
    return Http::recorded(fn (Request $request) => str_contains($request->url(), 'fcm.googleapis.com'))
        ->sole()[0]['message'];
}

afterEach(function () {
    $path = (string) config('services.fcm.credentials');

    if (str_starts_with($path, sys_get_temp_dir())) {
        @unlink($path);
    }
});

test('a device follows the last user who signed in', function () {
    [$first, $second] = User::factory()->patient()->count(2)->create()->all();

    $this->postJson('/api/device-tokens', ['token' => 'device', 'locale' => 'fr'], pushHeaders($first))->assertNoContent();
    $this->postJson('/api/device-tokens', ['token' => 'device', 'locale' => 'ar'], pushHeaders($second))->assertNoContent();

    expect(DeviceToken::sole())->user_id->toBe($second->id)->locale->toBe('ar');
});

test('registering a device requires a user, a token and a supported language', function () {
    $this->postJson('/api/device-tokens', ['token' => 'device', 'locale' => 'fr'])->assertUnauthorized();
    $this->postJson('/api/device-tokens', ['locale' => 'de'], pushHeaders(User::factory()->patient()->create()))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['token', 'locale']);
});

test('users can only remove their own devices', function () {
    $device = DeviceToken::factory()->create();

    $this->deleteJson('/api/device-tokens', ['token' => $device->token], pushHeaders(User::factory()->patient()->create()))
        ->assertNoContent();
    expect(DeviceToken::count())->toBe(1);

    $this->deleteJson('/api/device-tokens', ['token' => $device->token], pushHeaders($device->user))->assertNoContent();
    expect(DeviceToken::count())->toBe(0);
});

test('a notification is pushed to every device of its recipient only', function () {
    Queue::fake();
    configureFcm();
    $user = User::factory()->patient()->create();
    $devices = DeviceToken::factory()->count(2)->create(['user_id' => $user->id]);
    DeviceToken::factory()->create();

    app(NotificationService::class)->notify($user->id, AppNotification::TYPE_VISIT_STARTED, 'Titre', 'Texte');
    app(NotificationService::class)->notifyMany([$user->id], AppNotification::TYPE_VISIT_STARTED, 'Titre', 'Texte');

    Queue::assertPushed(SendPushNotification::class, 4);
    expect(Queue::pushed(SendPushNotification::class)->pluck('deviceToken.id')->unique()->sort()->values()->all())
        ->toBe($devices->pluck('id')->sort()->values()->all());
});

test('nothing is pushed while Firebase is not configured', function () {
    Queue::fake();
    $device = DeviceToken::factory()->create();

    app(NotificationService::class)->notify($device->user_id, AppNotification::TYPE_VISIT_STARTED, 'Titre', 'Texte');

    Queue::assertNotPushed(SendPushNotification::class);
});

test('a push uses the device language and leaves private details out', function () {
    fakeFcm();
    $device = DeviceToken::factory()->create(['locale' => 'en']);

    app(NotificationService::class)->notify(
        $device->user_id,
        AppNotification::TYPE_MESSAGE,
        'Nouveau message de Samira',
        'Vos résultats sont prêts',
        ['visit_id' => 7, 'care_request_id' => 9, 'sender_name' => 'Samira'],
    );

    $message = sentPush();

    expect($message['token'])->toBe($device->token)
        ->and($message['notification'])->toBe(['title' => 'New message', 'body' => 'Open the app to see the details.'])
        ->and($message['data'])->toBe([
            'notification_id' => (string) AppNotification::sole()->id,
            'user_id' => (string) $device->user_id,
            'type' => 'message',
            'care_request_id' => '9',
            'visit_id' => '7',
        ])
        ->and($message['android']['notification'])->toBe(['channel_id' => 'clinigoo_alerts', 'tag' => 'chat-7'])
        ->and(json_encode($message))->not->toContain('Samira')->not->toContain('résultats');
});

test('the access token is signed by the service account and reused', function () {
    fakeFcm();
    $device = DeviceToken::factory()->create();

    foreach (range(1, 2) as $ignored) {
        app(NotificationService::class)->notify($device->user_id, AppNotification::TYPE_VISIT_STARTED, 'Titre', 'Texte');
    }

    $tokenRequest = Http::recorded(fn (Request $request) => str_contains($request->url(), 'oauth2'))->sole()[0];
    [$header, $claims, $signature] = explode('.', $tokenRequest['assertion']);
    $decode = fn (string $part): string => base64_decode(strtr($part, '-_', '+/'));
    $credentials = json_decode(file_get_contents(config('services.fcm.credentials')), true);
    $publicKey = openssl_pkey_get_details(openssl_pkey_get_private($credentials['private_key']))['key'];

    expect(openssl_verify("{$header}.{$claims}", $decode($signature), $publicKey, OPENSSL_ALGO_SHA256))->toBe(1)
        ->and(json_decode($decode($claims), true)['iss'])->toBe($credentials['client_email']);
    Http::assertSentCount(3);
});

test('a device that uninstalled the app is forgotten', function () {
    fakeFcm(404, ['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]]);
    $device = DeviceToken::factory()->create();

    SendPushNotification::dispatch(AppNotification::factory()->create(['user_id' => $device->user_id]), $device);

    expect(DeviceToken::count())->toBe(0);
});

test('a Firebase outage keeps the device and lets the job retry', function () {
    fakeFcm(503, ['error' => ['status' => 'UNAVAILABLE']]);
    $device = DeviceToken::factory()->create();
    $notification = AppNotification::factory()->create(['user_id' => $device->user_id]);

    expect(fn () => SendPushNotification::dispatchSync($notification, $device))->toThrow(RequestException::class)
        ->and(DeviceToken::count())->toBe(1);
});

test('read, outdated and reassigned notifications are not pushed', function () {
    fakeFcm();
    $device = DeviceToken::factory()->create();

    SendPushNotification::dispatch(AppNotification::factory()->read()->create(['user_id' => $device->user_id]), $device);
    SendPushNotification::dispatch(AppNotification::factory()->create(), $device);
    $old = AppNotification::factory()->create(['user_id' => $device->user_id]);
    $this->travel(61)->minutes();
    SendPushNotification::dispatch($old, $device);

    Http::assertNothingSent();
});
