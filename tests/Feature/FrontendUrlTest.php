<?php

use App\Mail\ProfessionalDocumentReviewedMail;
use App\Mail\ProfessionalDossierReviewedMail;
use App\Mail\ProfessionalProfileChangesReviewedMail;
use App\Mail\ProfessionalRegisteredMail;
use App\Models\ProfessionalDocument;
use App\Models\User;

beforeEach(fn () => config(['app.frontend_url' => 'https://app.clinigoo.test/']));

test('verification links use the configured frontend url', function () {
    $user = User::factory()->professional()->unverified()->create();

    expect(ProfessionalRegisteredMail::buildVerificationUrl($user))
        ->toStartWith('https://app.clinigoo.test/professional/verify-email?');

    $this->get("/api/professional/verify-email/{$user->id}/invalid")
        ->assertSee('https://app.clinigoo.test/login')
        ->assertDontSee('localhost:3000');
});

test('review emails link to the configured frontend url', function () {
    $user = User::factory()->withProfessionalProfile()->create();
    $profile = $user->professionalProfile;
    $document = ProfessionalDocument::factory()->create(['professional_profile_id' => $profile->id]);

    $mails = [
        new ProfessionalDocumentReviewedMail($user, $profile, $document, 'validate'),
        new ProfessionalDossierReviewedMail($user, $profile, 'validate'),
        new ProfessionalProfileChangesReviewedMail($user, $profile, 'approve'),
    ];

    foreach ($mails as $mail) {
        $mail->assertSeeInHtml('https://app.clinigoo.test/login');
        $mail->assertDontSeeInHtml('localhost:3000');
    }
});
