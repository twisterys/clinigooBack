<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

function professionalLocationHeaders(User $user): array
{
    return ['Authorization' => 'Bearer '.Auth::guard('api')->login($user)];
}

test('an authenticated professional can save their location', function () {
    $user = User::factory()->professional()->create();
    $profile = $user->professionalProfile()->create([
        'first_name' => 'Pro',
        'last_name' => 'Location',
    ]);

    $response = $this->putJson('/api/professional/location', [
        'latitude' => 33.5731108,
        'longitude' => -7.5898435,
        'accuracy' => 12.5,
    ], professionalLocationHeaders($user));

    $response->assertOk()
        ->assertJsonPath('last_latitude', 33.5731108)
        ->assertJsonPath('last_longitude', -7.5898435)
        ->assertJsonPath('last_location_accuracy', 12.5);
    expect($response->json('last_location_at'))->not->toBeNull();

    $profile->refresh();
    expect($profile->last_latitude)->toBe(33.5731108)
        ->and($profile->last_longitude)->toBe(-7.5898435)
        ->and($profile->last_location_accuracy)->toBe(12.5)
        ->and($profile->last_location_at)->not->toBeNull()
        ->and($profile->last_location_at->isAfter(now()->subMinute()))->toBeTrue()
        ->and($profile->last_location_at->isBefore(now()->addMinute()))->toBeTrue();

    $this->assertDatabaseHas('professional_profiles', [
        'id' => $profile->id,
        'last_location_accuracy' => 12.5,
    ]);
});

test('invalid location input is rejected with 422', function () {
    $user = User::factory()->professional()->create();
    $headers = professionalLocationHeaders($user);

    $this->putJson('/api/professional/location', [
        'longitude' => -7.5898435,
    ], $headers)->assertUnprocessable()->assertJsonValidationErrors(['latitude']);

    $this->putJson('/api/professional/location', [
        'latitude' => 91,
        'longitude' => -7.5898435,
    ], $headers)->assertUnprocessable()->assertJsonValidationErrors(['latitude']);

    $this->putJson('/api/professional/location', [
        'latitude' => 33.5731108,
        'longitude' => -181,
    ], $headers)->assertUnprocessable()->assertJsonValidationErrors(['longitude']);
});

test('saving a location requires authentication', function () {
    $this->putJson('/api/professional/location', [
        'latitude' => 33.5731108,
        'longitude' => -7.5898435,
    ])->assertUnauthorized();
});

test('a non-professional user cannot save a location', function () {
    $user = User::factory()->patient()->create();

    $this->putJson('/api/professional/location', [
        'latitude' => 33.5731108,
        'longitude' => -7.5898435,
    ], professionalLocationHeaders($user))->assertForbidden();
});
