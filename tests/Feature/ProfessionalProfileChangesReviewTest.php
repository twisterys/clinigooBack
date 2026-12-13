<?php

use App\Enums\ProfessionalStatus;
use App\Mail\ProfessionalProfileChangesReviewedMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    Mail::fake();
});

function createValidatedProfessionalWithAvatar(): array
{
    $user = User::factory()->professional()->create();
    $token = Auth::guard('api')->login($user);

    $profile = $user->professionalProfile()->create([
        'first_name' => 'Salma',
        'last_name' => 'Berrada',
        'status' => ProfessionalStatus::Validated,
        'is_available' => true,
        'bio' => 'Ancienne biographie validée.',
    ]);

    $oldAvatarPath = "professional_avatars/{$profile->id}/old-avatar.jpg";
    Storage::disk('public')->put($oldAvatarPath, 'old-avatar-content');
    $profile->update(['avatar' => $oldAvatarPath]);

    return [$user, $token, $profile->fresh()];
}

test('validated professional bio and avatar changes stay pending until admin approval', function () {
    [$user, $proToken, $profile] = createValidatedProfessionalWithAvatar();
    $admin = User::factory()->admin()->create();
    $adminToken = Auth::guard('admin')->login($admin);

    $response = $this->withHeader('Authorization', "Bearer {$proToken}")
        ->post('/api/professional/profile', [
            'bio' => 'Nouvelle biographie soumise.',
            'avatar' => UploadedFile::fake()->image('nouvel-avatar.jpg'),
        ]);

    $response->assertOk()
        ->assertJsonPath('status', 'pending_verification')
        ->assertJsonPath('profile.bio', 'Ancienne biographie validée.');

    $profile->refresh();
    expect($profile->status)->toBe(ProfessionalStatus::PendingChanges)
        ->and($profile->bio)->toBe('Ancienne biographie validée.')
        ->and($profile->avatar)->toBe("professional_avatars/{$profile->id}/old-avatar.jpg")
        ->and($profile->pending_data['bio'])->toBe('Nouvelle biographie soumise.')
        ->and($profile->pending_data['avatar'])->toStartWith("professional_avatars/pending/{$profile->id}/");

    $pendingAvatarPath = $profile->pending_data['avatar'];
    Storage::disk('public')->assertExists($pendingAvatarPath);

    // The admin dossier must expose a resolvable URL for the pending avatar
    // so the admin web app can display and examine the uploaded photo.
    $this->withHeader('Authorization', "Bearer {$adminToken}")
        ->getJson("/api/admin/professionals/{$profile->id}")
        ->assertOk()
        ->assertJsonPath('pending_changes.avatar', $pendingAvatarPath)
        ->assertJsonPath('pending_changes.avatar_url', fn ($url) => is_string($url) && str_contains($url, $pendingAvatarPath))
        ->assertJsonPath('pending_changes.bio', 'Nouvelle biographie soumise.');

    $approveRes = $this->withHeader('Authorization', "Bearer {$adminToken}")
        ->postJson("/api/admin/professionals/{$profile->id}/review-changes", [
            'decision' => 'approve',
        ]);

    $approveRes->assertOk()
        ->assertJsonPath('profile.bio', 'Nouvelle biographie soumise.');

    $profile->refresh();
    expect($profile->status)->toBe(ProfessionalStatus::Validated)
        ->and($profile->bio)->toBe('Nouvelle biographie soumise.')
        ->and($profile->pending_data)->toBeNull()
        ->and($profile->avatar)->toStartWith("professional_avatars/{$profile->id}/")
        ->and($profile->avatar)->not->toBe("professional_avatars/{$profile->id}/old-avatar.jpg");

    Storage::disk('public')->assertExists($profile->avatar);
    Storage::disk('public')->assertMissing($pendingAvatarPath);
    Storage::disk('public')->assertMissing("professional_avatars/{$profile->id}/old-avatar.jpg");

    Mail::assertQueued(ProfessionalProfileChangesReviewedMail::class, function ($mail) use ($user) {
        return $mail->hasTo($user->email)
            && $mail->isApproved === true
            && in_array('Biographie', $mail->changedFields, true)
            && in_array('Photo de profil', $mail->changedFields, true);
    });
});

test('admin rejection reverts bio and avatar changes and emails the reason', function () {
    [$user, $proToken, $profile] = createValidatedProfessionalWithAvatar();
    $admin = User::factory()->admin()->create();
    $adminToken = Auth::guard('admin')->login($admin);

    $this->withHeader('Authorization', "Bearer {$proToken}")
        ->post('/api/professional/profile', [
            'bio' => 'Biographie non conforme.',
            'avatar' => UploadedFile::fake()->image('avatar-refuse.jpg'),
        ])->assertOk()
        ->assertJsonPath('status', 'pending_verification');

    $profile->refresh();
    $pendingAvatarPath = $profile->pending_data['avatar'];
    Storage::disk('public')->assertExists($pendingAvatarPath);

    $rejectRes = $this->withHeader('Authorization', "Bearer {$adminToken}")
        ->postJson("/api/admin/professionals/{$profile->id}/review-changes", [
            'decision' => 'reject',
            'reason' => 'La photo de profil est floue et la biographie contient des informations promotionnelles.',
        ]);

    $rejectRes->assertOk();

    $profile->refresh();
    expect($profile->status)->toBe(ProfessionalStatus::Validated)
        ->and($profile->bio)->toBe('Ancienne biographie validée.')
        ->and($profile->avatar)->toBe("professional_avatars/{$profile->id}/old-avatar.jpg")
        ->and($profile->pending_data)->toBeNull();

    Storage::disk('public')->assertMissing($pendingAvatarPath);
    Storage::disk('public')->assertExists("professional_avatars/{$profile->id}/old-avatar.jpg");

    Mail::assertQueued(ProfessionalProfileChangesReviewedMail::class, function ($mail) use ($user) {
        return $mail->hasTo($user->email)
            && $mail->isApproved === false
            && $mail->rejectionReason === 'La photo de profil est floue et la biographie contient des informations promotionnelles.';
    });

    $mailable = new ProfessionalProfileChangesReviewedMail(
        $user,
        $profile,
        'reject',
        ['bio' => 'Biographie non conforme.', 'avatar' => 'professional_avatars/pending/x.jpg'],
        'La photo de profil est floue et la biographie contient des informations promotionnelles.',
    );
    $mailable->assertSeeInHtml('La photo de profil est floue');
    $mailable->assertSeeInHtml('Biographie');
    $mailable->assertSeeInHtml('Photo de profil');
});

test('non-validated professional bio and avatar changes are applied directly', function () {
    $user = User::factory()->professional()->create();
    $proToken = Auth::guard('api')->login($user);

    $profile = $user->professionalProfile()->create([
        'first_name' => 'Omar',
        'last_name' => 'Alaoui',
        'status' => ProfessionalStatus::Draft,
        'bio' => 'Bio initiale.',
    ]);

    $response = $this->withHeader('Authorization', "Bearer {$proToken}")
        ->post('/api/professional/profile', [
            'bio' => 'Bio appliquée directement.',
            'avatar' => UploadedFile::fake()->image('avatar.jpg'),
        ]);

    $response->assertOk()
        ->assertJsonPath('profile.bio', 'Bio appliquée directement.');

    $profile->refresh();
    expect($profile->status)->toBe(ProfessionalStatus::Draft)
        ->and($profile->bio)->toBe('Bio appliquée directement.')
        ->and($profile->pending_data)->toBeNull()
        ->and($profile->avatar)->toStartWith("professional_avatars/{$profile->id}/");

    Storage::disk('public')->assertExists($profile->avatar);
    Mail::assertNothingQueued();
});

test('dossier validate/reject actions are blocked while profile changes are pending review', function () {
    [, $proToken, $profile] = createValidatedProfessionalWithAvatar();
    $admin = User::factory()->admin()->create();
    $adminToken = Auth::guard('admin')->login($admin);

    $this->withHeader('Authorization', "Bearer {$proToken}")
        ->post('/api/professional/profile', [
            'bio' => 'Nouvelle biographie soumise.',
        ])->assertOk()
        ->assertJsonPath('status', 'pending_verification');

    // Whole-dossier decisions must not be available for a bio/avatar review:
    // only the review-changes endpoint may decide on the modifications.
    $this->withHeader('Authorization', "Bearer {$adminToken}")
        ->postJson("/api/admin/professionals/{$profile->id}/verify", [
            'decision' => 'validate',
        ])->assertStatus(422)
        ->assertJsonValidationErrors(['dossier']);

    $this->withHeader('Authorization', "Bearer {$adminToken}")
        ->postJson("/api/admin/professionals/{$profile->id}/verify", [
            'decision' => 'reject',
            'reason' => 'Motif quelconque.',
        ])->assertStatus(422)
        ->assertJsonValidationErrors(['dossier']);

    $profile->refresh();
    expect($profile->status)->toBe(ProfessionalStatus::PendingChanges)
        ->and($profile->pending_data['bio'])->toBe('Nouvelle biographie soumise.');
});

test('invalid avatar file is rejected with validation errors', function () {
    [, $proToken] = createValidatedProfessionalWithAvatar();

    $response = $this->withHeader('Authorization', "Bearer {$proToken}")
        ->post('/api/professional/profile', [
            'bio' => 'Bio valide.',
            'avatar' => UploadedFile::fake()->create('document.pdf', 100, 'application/pdf'),
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['avatar']);
});
