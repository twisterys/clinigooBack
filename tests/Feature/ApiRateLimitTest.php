<?php

use App\Models\User;
use Illuminate\Support\Facades\Mail;

test('repeated failed logins are blocked for that account only', function (string $path) {
    $user = User::factory()->admin()->create();
    $credentials = ['email' => $user->email, 'password' => 'wrong-password'];

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson($path, $credentials)->assertUnauthorized();
    }

    $this->postJson($path, [...$credentials, 'email' => mb_strtoupper($user->email)])
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertJsonPath('message', 'Trop de tentatives. Veuillez réessayer dans une minute.');

    $this->postJson($path, ['email' => 'someone.else@clinigoo.test', 'password' => 'wrong-password'])
        ->assertUnauthorized();
})->with(['/api/auth/login', '/api/admin/auth/login']);

test('email codes cannot be guessed from several addresses', function () {
    $user = User::factory()->professional()->unverified()->create();
    $code = $user->generateEmailVerificationCode();
    $wrongCode = $code === '000000' ? '111111' : '000000';

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$attempt}"])
            ->postJson('/api/professional/verify-email', ['email' => $user->email, 'code' => $wrongCode])
            ->assertUnprocessable();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.99'])
        ->postJson('/api/professional/verify-email', ['email' => $user->email, 'code' => $code])
        ->assertTooManyRequests();

    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

test('verification emails cannot be requested endlessly', function () {
    Mail::fake();
    $user = User::factory()->withProfessionalProfile()->unverified()->create();

    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $this->postJson('/api/professional/resend-verification', ['email' => $user->email])->assertOk();
    }

    $this->postJson('/api/professional/resend-verification', ['email' => $user->email])->assertTooManyRequests();
    Mail::assertQueuedCount(3);
});

test('sign-up and account lookup endpoints are rate limited', function (string $path, int $allowed) {
    for ($attempt = 1; $attempt <= $allowed; $attempt++) {
        expect($this->postJson($path)->status())->not->toBe(429);
    }

    $this->postJson($path)->assertTooManyRequests();
})->with([
    ['/api/auth/register', 10],
    ['/api/public/professionals', 10],
    ['/api/professionals', 10],
    ['/api/public/professionals/check-unique', 30],
    ['/api/professionals/check-unique', 30],
    ['/api/professional/verification-status', 30],
]);

test('password changes are rate limited', function (string $guard, string $path) {
    $token = auth($guard)->login(User::factory()->admin()->create());
    $headers = ['Authorization' => "Bearer {$token}"];
    $payload = ['current_password' => 'wrong-password', 'password' => 'new-password'];

    for ($attempt = 1; $attempt <= 6; $attempt++) {
        $this->putJson($path, $payload, $headers)->assertUnprocessable();
    }

    $this->putJson($path, $payload, $headers)->assertTooManyRequests();
})->with([
    ['api', '/api/auth/password'],
    ['admin', '/api/admin/auth/password'],
]);
