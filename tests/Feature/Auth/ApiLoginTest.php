<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('user can login via api', function () {
    $user = User::factory()->create([
        'password' => bcrypt('password'),
    ]);

    $response = $this->postJson('/api/auth/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertStatus(200)
        ->assertJsonStructure([
            'access_token',
            'token_type',
            'expires_in',
        ]);
});

test('user can get their profile via api', function () {
    $user = User::factory()->create();

    $token = auth('api')->login($user);

    $response = $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/auth/me');

    $response->assertStatus(200)
        ->assertJson([
            'email' => $user->email,
        ]);
});

test('user can logout via api', function () {
    $user = User::factory()->create();
    $token = auth('api')->login($user);

    $response = $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/api/auth/logout');

    $response->assertStatus(200);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/auth/me')
        ->assertStatus(401);
});

test('user can refresh an expired token within refresh_ttl', function () {
    $user = User::factory()->create();
    auth('api')->factory()->setTTL(1);
    $token = auth('api')->login($user);
    auth('api')->forgetUser();

    // Travel past access TTL (1 min) while still inside refresh TTL
    $this->travel(5)->minutes();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/auth/me')
        ->assertStatus(401);

    $refreshResponse = $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/api/auth/refresh')
        ->assertOk()
        ->assertJsonStructure(['access_token', 'token_type', 'expires_in']);

    $newToken = $refreshResponse->json('access_token');
    auth('api')->forgetUser()->unsetToken();

    $this->withHeader('Authorization', 'Bearer '.$newToken)
        ->getJson('/api/auth/me')
        ->assertOk()
        ->assertJson(['email' => $user->email]);
});

test('refresh returns 401 when no token is provided', function () {
    $this->postJson('/api/auth/refresh')->assertStatus(401);
});
