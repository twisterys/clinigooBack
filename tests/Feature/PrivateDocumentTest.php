<?php

use App\Models\Address;
use App\Models\Beneficiary;
use App\Models\CareRequest;
use App\Models\CareRequestDocument;
use App\Models\ProfessionalDocument;
use App\Models\ProfessionDocument;
use App\Models\Service;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

const PDF_CONTENT = "%PDF-1.4\n%private medical content";

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
});

function storedCareRequestDocument(string $content = PDF_CONTENT, string $name = 'ordonnance.pdf'): CareRequestDocument
{
    $path = "care_requests/documents/{$name}";
    Storage::disk('local')->put($path, $content);

    return CareRequest::factory()->create()->documents()->create([
        'original_name' => $name,
        'file_path' => $path,
        'mime_type' => 'application/pdf',
        'file_size' => strlen($content),
    ]);
}

function storedProfessionalDocument(): ProfessionalDocument
{
    $document = ProfessionalDocument::factory()->create();
    Storage::disk('local')->put($document->file_path, PDF_CONTENT);

    return $document;
}

test('care request uploads are stored privately and opened with the returned link', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'api')->post('/api/care-requests', [
        'service_id' => Service::factory()->create()->id,
        'beneficiary_id' => Beneficiary::factory()->create(['user_id' => $user->id])->id,
        'address_id' => Address::factory()->create(['user_id' => $user->id])->id,
        'urgent' => true,
        'documents' => [UploadedFile::fake()->createWithContent('ordonnance.pdf', PDF_CONTENT)],
    ])->assertCreated();

    $path = CareRequestDocument::sole()->file_path;
    Storage::disk('local')->assertExists($path);
    Storage::disk('public')->assertMissing($path);

    $file = $this->get($response->json('documents.0.url'))->assertOk();
    expect($file->streamedContent())->toBe(PDF_CONTENT)
        ->and($file->headers->get('Content-Disposition'))->toStartWith('inline')
        ->and($file->headers->get('Cache-Control'))->toContain('no-store');
});

test('professional uploads are stored privately and replace the previous private file', function () {
    $user = User::factory()->withProfessionalProfile()->create();
    $type = ProfessionDocument::factory()->create(['formats' => ['pdf']]);
    $upload = fn () => $this->actingAs($user, 'api')->post('/api/professional/documents', [
        'profession_document_id' => $type->id,
        'file' => UploadedFile::fake()->createWithContent('cin.pdf', PDF_CONTENT),
    ])->assertCreated();

    $upload();
    $firstPath = ProfessionalDocument::sole()->file_path;
    $url = $upload()->json('document.url');
    $secondPath = ProfessionalDocument::sole()->file_path;

    Storage::disk('local')->assertMissing($firstPath)->assertExists($secondPath);
    expect(Storage::disk('public')->allFiles())->toBe([]);
    $this->get($url)->assertOk();
});

test('documents cannot be opened without a valid link', function (Closure $makeDocument) {
    $this->actingAs(User::factory()->admin()->create(), 'admin');
    $document = $makeDocument();
    $url = $document->url;

    $this->get(strtok($url, '?'))->assertForbidden();
    $this->get(str_replace("/{$document->id}?", "/{$makeDocument()->id}?", $url))->assertForbidden();
    expect($this->get('/storage/'.$document->file_path)->status())->toBeIn([403, 404]);

    $this->get($url)->assertOk();
    $this->travel(61)->minutes();
    $this->get($url)->assertForbidden();
})->with([
    'care request' => [fn () => storedCareRequestDocument()],
    'professional' => [fn () => storedProfessionalDocument()],
]);

test('a link to a missing file returns 404', function () {
    $this->actingAs(User::factory()->admin()->create(), 'admin');
    $document = storedCareRequestDocument();
    Storage::disk('local')->delete($document->file_path);

    $this->get($document->url)->assertNotFound();
});

test('files the browser could execute are downloaded instead of displayed', function () {
    $this->actingAs(User::factory()->admin()->create(), 'admin');
    $document = storedCareRequestDocument('<html><script>alert(1)</script></html>', 'page.html');

    $response = $this->get($document->url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment');
});

test('only the owner and admins can use the professional download endpoints', function () {
    $document = storedProfessionalDocument();
    $profile = $document->professionalProfile;
    $ownerPath = "/api/professional/documents/{$document->id}/download";
    $adminPath = "/api/admin/professionals/{$profile->id}/documents/{$document->id}/download";
    $otherProfessional = User::factory()->withProfessionalProfile()->create();
    $profile->user->forceFill(['type' => 'professional'])->save();

    $this->getJson($ownerPath)->assertUnauthorized();
    $this->actingAs($otherProfessional, 'api')->getJson($ownerPath)->assertNotFound();
    $this->actingAs($profile->user, 'api')->get($ownerPath)->assertOk();

    $this->getJson($adminPath)->assertUnauthorized();
    $this->actingAs(User::factory()->admin()->create(), 'admin')->get($adminPath)->assertOk();
});

test('the command moves existing documents and leaves other public files alone', function () {
    $public = Storage::disk('public');
    $public->put('professional_documents/1/cin.pdf', 'identity');
    $public->put('care_requests/documents/scan.pdf', 'medical');
    $public->put('professional_avatars/1/photo.jpg', 'avatar');

    $this->artisan('documents:make-private')->assertSuccessful();
    $this->artisan('documents:make-private')->assertSuccessful();

    expect($public->allFiles())->toBe(['professional_avatars/1/photo.jpg'])
        ->and(Storage::disk('local')->get('professional_documents/1/cin.pdf'))->toBe('identity')
        ->and(Storage::disk('local')->get('care_requests/documents/scan.pdf'))->toBe('medical');
});

test('the command never overwrites a different private file', function () {
    Storage::disk('public')->put('professional_documents/1/cin.pdf', 'old');
    Storage::disk('local')->put('professional_documents/1/cin.pdf', 'new');

    $this->artisan('documents:make-private')->assertFailed();

    expect(Storage::disk('local')->get('professional_documents/1/cin.pdf'))->toBe('new')
        ->and(Storage::disk('public')->get('professional_documents/1/cin.pdf'))->toBe('old');
});

test('care request attachments are visible to their patient, any professional and admins only', function () {
    $document = storedCareRequestDocument();
    $owner = $document->careRequest->user;

    expect($document->url)->toBeNull();

    foreach ([
        [$owner, 'api', true],
        [User::factory()->create(['type' => 'patient']), 'api', false],
        [User::factory()->create(['type' => 'professional']), 'api', true],
        [User::factory()->admin()->create(), 'admin', true],
    ] as [$user, $guard, $allowed]) {
        $this->actingAs($user, $guard);
        $url = $document->url;

        if (! $allowed) {
            expect($url)->toBeNull();

            continue;
        }

        $this->get($url)->assertOk();
    }
});

test('professional documents are visible to their owner and admins only', function () {
    $document = storedProfessionalDocument();

    expect($document->url)->toBeNull();

    $this->actingAs(User::factory()->create(['type' => 'professional']), 'api');
    expect($document->url)->toBeNull();

    $this->actingAs($document->professionalProfile->user, 'api');
    $this->get($document->url)->assertOk();

    $this->actingAs(User::factory()->admin()->create(), 'admin');
    $this->get($document->url)->assertOk();
});

test('a link stops working when its user loses access and cannot be reused for another user', function () {
    $document = storedCareRequestDocument();
    $professional = User::factory()->create(['type' => 'professional']);
    $this->actingAs($professional, 'api');
    $url = $document->url;

    $this->get(str_replace("viewer={$professional->id}", 'viewer='.$document->careRequest->user_id, $url))->assertForbidden();
    $this->get($url)->assertOk();

    $professional->forceFill(['type' => 'patient'])->save();
    $this->get($url)->assertForbidden();
});

test('the admin care request page returns working attachment links', function () {
    $document = storedCareRequestDocument();

    $url = $this->actingAs(User::factory()->admin()->create(), 'admin')
        ->getJson("/api/admin/care-requests/{$document->care_request_id}")
        ->assertOk()
        ->json('documents.0.url');

    $this->get($url)->assertOk();
});
