<?php

use App\Enums\ProfessionalStatus;
use App\Models\CareRequest;
use App\Models\ProfessionalDocument;
use App\Models\ProfessionalProfile;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitReview;
use Illuminate\Support\Facades\Auth;

const PRIVATE_PROFESSIONAL_FIELDS = ['cin', 'phone', 'email', 'rejection_reason', 'submitted_documents', 'pending_changes'];

function professionalWithPrivateData(ProfessionalStatus $status): ProfessionalProfile
{
    $user = User::factory()->withProfessionalProfile([
        'id_number' => 'ZZ445566',
        'phone' => '+212699887766',
        'status' => $status,
    ])->create();
    ProfessionalDocument::factory()->create(['professional_profile_id' => $user->professionalProfile->id]);

    return $user->professionalProfile;
}

test('a professional profile requires authentication', function (string $path) {
    $profile = professionalWithPrivateData(ProfessionalStatus::Validated);

    $this->getJson("{$path}/{$profile->id}")->assertUnauthorized();
})->with(['/api/professionals', '/api/public/professionals']);

test('other users see an approved professional without private data', function (ProfessionalStatus $status) {
    $profile = professionalWithPrivateData($status);
    $token = Auth::guard('api')->login(User::factory()->patient()->create());

    $this->getJson("/api/professionals/{$profile->id}", ['Authorization' => "Bearer {$token}"])
        ->assertOk()
        ->assertJsonPath('full_name', $profile->full_name)
        ->assertJsonMissingPaths(PRIVATE_PROFESSIONAL_FIELDS);
})->with([ProfessionalStatus::Validated, ProfessionalStatus::PendingChanges]);

test('other users cannot see a professional who is not approved', function () {
    $profile = professionalWithPrivateData(ProfessionalStatus::Pending);
    $token = Auth::guard('api')->login(User::factory()->patient()->create());

    $this->getJson("/api/professionals/{$profile->id}", ['Authorization' => "Bearer {$token}"])->assertNotFound();
});

test('a professional sees their own full registration status', function () {
    $profile = professionalWithPrivateData(ProfessionalStatus::Pending);
    $token = Auth::guard('api')->login($profile->user);

    $this->getJson("/api/professionals/{$profile->id}", ['Authorization' => "Bearer {$token}"])
        ->assertOk()
        ->assertJsonPath('cin', 'ZZ445566')
        ->assertJsonPath('phone', '+212699887766')
        ->assertJsonCount(1, 'submitted_documents');
});

test('a professional without a linked profession can be opened', function (?string $profession, ?string $expected) {
    $profile = professionalWithPrivateData(ProfessionalStatus::Validated);
    $profile->forceFill(['profession_id' => null])->save();
    $profile->user->forceFill(['profession' => $profession])->save();
    $token = Auth::guard('api')->login(User::factory()->patient()->create());

    $this->getJson("/api/professionals/{$profile->id}", ['Authorization' => "Bearer {$token}"])
        ->assertOk()
        ->assertJsonPath('profession.id', $expected);
})->with([
    'none' => [null, null],
    'only on the account' => ['medecin_generaliste', 'medecin_generaliste'],
]);

test('the profile shows 5 stars until patients review the professional, then the real average', function () {
    $profile = professionalWithPrivateData(ProfessionalStatus::Validated);
    $patient = User::factory()->patient()->create();
    $headers = ['Authorization' => 'Bearer '.Auth::guard('api')->login($patient)];

    $response = $this->getJson("/api/professionals/{$profile->id}", $headers)->assertOk();
    expect((float) $response->json('rating'))->toBe(5.0)
        ->and($response->json('review_count'))->toBe(0);

    foreach ([2, 3] as $rating) {
        $careRequest = CareRequest::factory()->create(['user_id' => $patient->id]);
        $visit = Visit::create([
            'care_request_id' => $careRequest->id,
            'professional_id' => $profile->user_id,
            'patient_id' => $patient->id,
            'service_id' => $careRequest->service_id,
            'price' => 100,
            'status' => Visit::STATUS_COMPLETED,
        ]);
        VisitReview::create([
            'visit_id' => $visit->id,
            'reviewer_id' => $patient->id,
            'reviewee_id' => $profile->user_id,
            'reviewer_role' => VisitReview::ROLE_PATIENT,
            'rating' => $rating,
        ]);
    }

    $this->getJson("/api/professionals/{$profile->id}", $headers)
        ->assertJsonPath('rating', 2.5)
        ->assertJsonPath('review_count', 2);
});
