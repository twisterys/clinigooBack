<?php

use App\Models\Address;
use App\Models\Beneficiary;
use App\Models\Profession;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

function careRequestProfessionSetup(): array
{
    $user = User::factory()->create();
    $token = Auth::guard('api')->login($user);

    $beneficiary = Beneficiary::factory()->create(['user_id' => $user->id]);
    $address = Address::factory()->create(['user_id' => $user->id]);

    $professionA = Profession::factory()->create(['name' => 'Infirmier']);
    $professionB = Profession::factory()->create(['name' => 'Kinésithérapeute']);
    $unrelatedProfession = Profession::factory()->create(['name' => 'Sage-Femme']);

    $service = Service::factory()->create(['name' => 'Injection à domicile']);
    $service->professions()->attach($professionA->id);
    $service->professions()->attach($professionB->id);

    $otherService = Service::factory()->create(['name' => 'Suivi de grossesse']);
    $otherService->professions()->attach($unrelatedProfession->id);

    return compact('user', 'token', 'beneficiary', 'address', 'professionA', 'professionB', 'unrelatedProfession', 'service', 'otherService');
}

function careRequestPayload(array $overrides = []): array
{
    return array_merge([
        'urgent' => false,
        'date' => '2026-12-20',
        'time' => '10:00',
        'description' => 'Besoin d\'un soin à domicile.',
    ], $overrides);
}

test('store derives profession_id from the service when not provided', function () {
    $s = careRequestProfessionSetup();

    $response = $this->withHeader('Authorization', "Bearer {$s['token']}")
        ->postJson('/api/care-requests', careRequestPayload([
            'serviceId' => $s['service']->id,
            'beneficiaryId' => $s['beneficiary']->id,
            'addressId' => $s['address']->id,
        ]));

    $response->assertCreated()
        ->assertJsonPath('service_id', $s['service']->id)
        ->assertJsonPath('profession_id', $s['professionA']->id);

    $this->assertDatabaseHas('care_requests', [
        'service_id' => $s['service']->id,
        'profession_id' => $s['professionA']->id,
    ]);
});

test('store keeps the explicitly provided profession_id when linked to the service', function () {
    $s = careRequestProfessionSetup();

    $response = $this->withHeader('Authorization', "Bearer {$s['token']}")
        ->postJson('/api/care-requests', careRequestPayload([
            'serviceId' => $s['service']->id,
            'professionId' => $s['professionB']->id,
            'beneficiaryId' => $s['beneficiary']->id,
            'addressId' => $s['address']->id,
        ]));

    $response->assertCreated()
        ->assertJsonPath('profession_id', $s['professionB']->id);
});

test('store rejects a profession that is not linked to the service', function () {
    $s = careRequestProfessionSetup();

    $response = $this->withHeader('Authorization', "Bearer {$s['token']}")
        ->postJson('/api/care-requests', careRequestPayload([
            'serviceId' => $s['service']->id,
            'professionId' => $s['unrelatedProfession']->id,
            'beneficiaryId' => $s['beneficiary']->id,
            'addressId' => $s['address']->id,
        ]));

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['profession_id']);
});

test('update re-derives profession_id when the service changes without a profession', function () {
    $s = careRequestProfessionSetup();

    $created = $this->withHeader('Authorization', "Bearer {$s['token']}")
        ->postJson('/api/care-requests', careRequestPayload([
            'serviceId' => $s['service']->id,
            'beneficiaryId' => $s['beneficiary']->id,
            'addressId' => $s['address']->id,
        ]))
        ->assertCreated()
        ->assertJsonPath('profession_id', $s['professionA']->id);

    $careRequestId = $created->json('id');

    $this->withHeader('Authorization', "Bearer {$s['token']}")
        ->putJson("/api/care-requests/{$careRequestId}", [
            'beneficiary_id' => $s['beneficiary']->id,
            'service_id' => $s['otherService']->id,
            'scheduled_at' => '2026-12-21 10:00:00',
        ])
        ->assertOk()
        ->assertJsonPath('service_id', $s['otherService']->id)
        ->assertJsonPath('profession_id', $s['unrelatedProfession']->id);
});
