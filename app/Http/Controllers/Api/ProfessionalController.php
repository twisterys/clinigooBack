<?php

namespace App\Http\Controllers\Api;

use App\Enums\DocumentVerificationStatus;
use App\Enums\HealthcareProfession;
use App\Enums\ProfessionalHistoryAction;
use App\Enums\ProfessionalStatus;
use App\Enums\UserType;
use App\Http\Controllers\Controller;
use App\Mail\ProfessionalRegisteredMail;
use App\Models\Profession;
use App\Models\ProfessionalDocument;
use App\Models\ProfessionalProfile;
use App\Models\ProfessionalSubscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\IdentityUniquenessService;
use App\Services\ProfessionalProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfessionalController extends Controller
{
    public function __construct(
        protected ProfessionalProfileService $profileService
    ) {}

    /**
     * Get the authenticated professional's profile or throw 403.
     */
    protected function getAuthenticatedProfile(): ProfessionalProfile
    {
        /** @var User|null $user */
        $user = Auth::guard('api')->user();

        if (! $user || ! $user->isProfessional()) {
            abort(403, 'Accès réservé aux professionnels de santé.');
        }

        /** @var ProfessionalProfile $profile */
        $profile = $user->professionalProfile()->firstOrCreate([
            'user_id' => $user->id,
        ], [
            'first_name' => $user->name,
            'last_name' => '',
        ]);

        return $profile;
    }

    /**
     * Public registration endpoint used by the web frontend.
     */
    public function publicRegister(Request $request): JsonResponse
    {
        $personal = $request->input('personal', []);

        $email = trim((string) ($personal['email'] ?? $request->input('email') ?? ''));
        $firstName = trim((string) ($personal['first_name'] ?? $request->input('first_name') ?? ''));
        $lastName = trim((string) ($personal['last_name'] ?? $request->input('last_name') ?? ''));
        $fullName = trim((string) ($personal['full_name'] ?? $request->input('name') ?? $request->input('full_name') ?? ''));

        if (empty($firstName) && empty($lastName) && ! empty($fullName)) {
            $parts = explode(' ', $fullName, 2);
            $firstName = $parts[0];
            $lastName = $parts[1] ?? '';
        } elseif (empty($fullName)) {
            $fullName = trim("{$firstName} {$lastName}");
        }

        $rawSex = $personal['sex'] ?? $personal['sexe'] ?? $request->input('sexe') ?? $request->input('sex') ?? 'M';
        $sex = match (strtoupper((string) $rawSex)) {
            'F', 'FEMME', 'FEMALE' => 'F',
            default => 'M',
        };

        $cin = strtoupper(trim((string) ($personal['cin'] ?? $request->input('id_number') ?? $request->input('cin') ?? '')));
        $phone = trim((string) ($personal['phone'] ?? $request->input('phone') ?? ''));
        $city = trim((string) ($personal['city'] ?? $request->input('city') ?? ''));
        $birthday = $personal['birthday'] ?? $personal['birth_date'] ?? $personal['date_of_birth'] ?? $request->input('birthday') ?? $request->input('birth_date');

        $rawProfession = $request->input('profession') ?? $request->input('profession_id');
        $professionEnum = HealthcareProfession::fromInput($rawProfession);
        $professionModel = $professionEnum ? Profession::where('slug', $professionEnum->value)->first() : null;
        $professionId = $professionModel?->id ?? (is_numeric($rawProfession) ? (int) $rawProfession : null);
        $professionValue = $professionEnum?->value ?? ($professionModel?->slug ?? null);

        $password = $personal['password'] ?? $request->input('password');
        $passwordConfirmation = $personal['password_confirmation'] ?? $request->input('password_confirmation');

        $errors = [];

        // 1. Profession validation
        if (! $professionEnum && ! $professionId) {
            $errors['profession'] = ['Veuillez sélectionner une des 6 professions de santé autorisées.'];
        }

        // 2. Personal info validation
        if (empty($firstName)) {
            $errors['personal.first_name'] = ['Le prénom est obligatoire.'];
        }
        if (empty($lastName)) {
            $errors['personal.last_name'] = ['Le nom est obligatoire.'];
        }
        if (empty($cin)) {
            $errors['personal.cin'] = ['Le numéro de CIN est obligatoire.'];
        } elseif (IdentityUniquenessService::isCinTaken($cin)) {
            $errors['personal.cin'] = ['Ce numéro de CIN est déjà associé à un compte.'];
            $errors['cin'] = ['Ce numéro de CIN est déjà associé à un compte.'];
        }

        if (empty($phone)) {
            $errors['personal.phone'] = ['Le numéro de téléphone est obligatoire.'];
        } elseif (IdentityUniquenessService::isPhoneTaken($phone)) {
            $errors['personal.phone'] = ['Ce numéro de téléphone est déjà associé à un compte.'];
            $errors['phone'] = ['Ce numéro de téléphone est déjà associé à un compte.'];
        }

        if (empty($city)) {
            $errors['personal.city'] = ['La ville est obligatoire.'];
        }

        if (empty($birthday)) {
            $errors['personal.birthday'] = ['La date de naissance est obligatoire.'];
        }

        // 3. Email & Password validation
        if (empty($email)) {
            $errors['personal.email'] = ['L\'adresse email est obligatoire.'];
        } elseif (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['personal.email'] = ['L\'adresse email est invalide.'];
        } elseif (IdentityUniquenessService::isEmailTaken($email)) {
            $errors['personal.email'] = ['Cette adresse email est déjà associée à un compte.'];
            $errors['email'] = ['Cette adresse email est déjà associée à un compte.'];
        }

        if (empty($password)) {
            $errors['password'] = ['Le mot de passe est obligatoire.'];
        } elseif (strlen((string) $password) < 8) {
            $errors['password'] = ['Le mot de passe doit comporter au moins 8 caractères.'];
        } elseif ($passwordConfirmation !== null && $password !== $passwordConfirmation) {
            $errors['password_confirmation'] = ['La confirmation du mot de passe ne correspond pas.'];
        }

        if (! empty($errors)) {
            return response()->json([
                'message' => 'Les informations fournies sont invalides.',
                'errors' => $errors,
            ], 422);
        }

        /** @var User $user */
        $user = User::create([
            'name' => $fullName ?: "{$firstName} {$lastName}",
            'email' => $email,
            'password' => Hash::make($password),
            'type' => UserType::Professional,
            'profession' => $professionValue,
        ]);

        $serviceIds = $request->input('selected_service_ids') ?? $request->input('services', []);
        $documents = $request->file('documents', []);

        $hasCompletedDossier = ! empty($serviceIds) && ! empty($documents);

        /** @var ProfessionalProfile $profile */
        $profile = $user->professionalProfile()->create([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'sexe' => $sex,
            'id_number' => $cin,
            'phone' => $phone,
            'city' => $city,
            'birthday' => $birthday ? date('Y-m-d', strtotime((string) $birthday)) : null,
            'profession' => $professionValue,
            'profession_id' => $professionId,
            'status' => $hasCompletedDossier ? ProfessionalStatus::Pending : ProfessionalStatus::Draft,
            'submitted_at' => $hasCompletedDossier ? now() : null,
        ]);

        // Sync services if provided
        if (! empty($serviceIds) && is_array($serviceIds)) {
            try {
                $this->profileService->syncProposedServices($profile, $serviceIds);
            } catch (\Exception $e) {
                // Ignore service sync errors during initial registration if not strict
            }
        }

        // Upload any attached documents
        if (is_array($documents)) {
            foreach ($documents as $docId => $file) {
                if ($file instanceof UploadedFile) {
                    try {
                        $this->profileService->uploadDocument($profile, (int) $docId, $file);
                    } catch (\Exception $e) {
                        // Continue uploading other documents
                    }
                }
            }
        }

        $profile->recordHistory(
            ProfessionalHistoryAction::DossierSubmitted,
            'Compte professionnel créé lors de l\'inscription web initiale.'
        );

        $token = Auth::guard('api')->login($user);

        $profile->load(['profession', 'services', 'documents.professionDocument']);

        $this->sendVerificationEmail($user, $profile);

        return response()->json([
            'id' => $profile->id,
            'status' => $profile->status->value,
            'status_label' => $profile->status->label(),
            'email_verified' => (bool) $user->hasVerifiedEmail(),
            'first_name' => $profile->first_name,
            'last_name' => $profile->last_name,
            'full_name' => $profile->full_name,
            'cin' => $profile->id_number,
            'phone' => $profile->phone,
            'city' => $profile->city,
            'birthday' => $profile->birthday ? (is_string($profile->birthday) ? $profile->birthday : $profile->birthday->format('Y-m-d')) : null,
            'email' => $user->email,
            'profession' => $profile->profession ? [
                'id' => $profile->profession->id,
                'name' => $profile->profession->name,
                'slug' => $profile->profession->slug,
            ] : ($professionEnum ? [
                'id' => $professionId ?? $professionEnum->value,
                'name' => $professionEnum->label(),
                'slug' => $professionEnum->value,
            ] : null),
            'selected_services' => $profile->services->map(fn ($s) => [
                'id' => $s->id,
                'name' => $s->name,
                'description' => $s->description ?? '',
                'icon' => $s->icon ?? '',
            ])->values()->all(),
            'submitted_documents' => $profile->documents->map(fn ($d) => [
                'id' => $d->id,
                'document_name' => $d->professionDocument?->name ?? 'Document',
                'status' => $d->status === DocumentVerificationStatus::Validated ? 'approved' : $d->status->value,
                'rejection_reason' => $d->rejection_reason,
                'url' => $d->url,
            ])->values()->all(),
            'access_token' => (string) $token,
            'token_type' => 'bearer',
            'message' => 'Inscription enregistrée avec succès. Bienvenue sur Clinigoo !',
        ], 201);
    }

    /**
     * Endpoint to check uniqueness of CIN and Email in real-time.
     */
    public function checkUniqueness(Request $request): JsonResponse
    {
        $email = trim((string) ($request->input('email') ?? ''));
        $cin = strtoupper(trim((string) ($request->input('cin') ?? '')));
        $phone = trim((string) ($request->input('phone') ?? ''));

        $errors = [];

        if (! empty($email)) {
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors['email'] = 'Format d\'email invalide.';
            } elseif (IdentityUniquenessService::isEmailTaken($email)) {
                $errors['email'] = 'Cette adresse email est déjà associée à un compte.';
            }
        }

        if (! empty($cin)) {
            if (IdentityUniquenessService::isCinTaken($cin)) {
                $errors['cin'] = 'Ce numéro de CIN est déjà associé à un compte.';
            }
        }

        if (! empty($phone)) {
            if (IdentityUniquenessService::isPhoneTaken($phone)) {
                $errors['phone'] = 'Ce numéro de téléphone est déjà associé à un compte.';
            }
        }

        if (! empty($errors)) {
            return response()->json([
                'available' => false,
                'errors' => $errors,
            ], 422);
        }

        return response()->json([
            'available' => true,
            'message' => 'Informations valides et disponibles.',
        ]);
    }

    /**
     * View a professional by ID.
     *
     * The owner gets the full registration status. Other authenticated users only
     * see approved professionals, without identity, contact or document data.
     */
    public function publicShow(int|string $id): JsonResponse
    {
        /** @var ProfessionalProfile $profile */
        $profile = ProfessionalProfile::with([
            'user',
            'profession',
            'services',
            'documents.professionDocument',
        ])->findOrFail($id);

        $isOwner = (int) $profile->user_id === (int) Auth::guard('api')->id();
        // Pending profile changes do not suspend an already validated professional.
        $isApproved = in_array($profile->status, [ProfessionalStatus::Validated, ProfessionalStatus::PendingChanges], true);
        abort_unless($isOwner || $isApproved, 404);

        $frontendStatus = match ($profile->status) {
            ProfessionalStatus::Validated => 'approved',
            ProfessionalStatus::PendingChanges => 'changes_pending',
            default => $profile->status->value,
        };

        $professionEnum = $profile->user?->profession;

        $data = [
            'id' => $profile->id,
            'status' => $frontendStatus,
            'full_name' => $profile->full_name,
            'bio' => $profile->bio,
            'avatar' => ProfessionalProfile::resolveAvatarUrl($profile->avatar),
            'avatar_url' => ProfessionalProfile::resolveAvatarUrl($profile->avatar),
            'rating' => $profile->rating,
            'review_count' => $profile->review_count,
            'created_at' => $profile->created_at?->format('d/m/Y'),
            'updated_at' => $profile->updated_at?->format('d/m/Y'),
            'profession' => $profile->profession ? [
                'id' => $profile->profession->id,
                'name' => $profile->profession->name,
            ] : ($professionEnum ? [
                'id' => $professionEnum->value,
                'name' => $professionEnum->label(),
            ] : null),
            'selected_services' => $profile->services->map(fn ($s) => [
                'id' => $s->id,
                'name' => $s->name,
                'description' => $s->description ?? '',
                'icon' => $s->icon ?? '',
            ])->values()->all(),
        ];

        if (! $isOwner) {
            return response()->json($data);
        }

        return response()->json([
            ...$data,
            'rejection_reason' => $profile->rejection_reason,
            'cin' => $profile->id_number,
            'phone' => $profile->phone,
            'email' => $profile->user?->email,
            'submitted_documents' => $profile->documents->map(fn ($d) => [
                'id' => $d->id,
                'document_name' => $d->professionDocument?->name ?? 'Document',
                'status' => $d->status === DocumentVerificationStatus::Validated ? 'approved' : $d->status->value,
                'rejection_reason' => $d->rejection_reason,
                'url' => $d->url,
            ])->values()->all(),
            'pending_changes' => $profile->pending_data,
        ]);
    }

    /**
     * Get full dossier and lifecycle status of the authenticated professional.
     */
    public function dossier(): JsonResponse
    {
        $profile = $this->getAuthenticatedProfile();

        return response()->json($this->profileService->getDossier($profile));
    }

    /**
     * Update profile information.
     *
     * Phone and availability are applied directly. Bio and avatar are
     * approval-gated: for an already validated professional they are queued
     * as pending changes until an admin approves or rejects them.
     */
    public function updateProfile(Request $request): JsonResponse
    {
        $profile = $this->getAuthenticatedProfile();

        $rules = [
            'bio' => ['nullable', 'string', 'max:2000'],
            'phone' => ['nullable', 'string', 'max:50'],
            'is_available' => ['nullable', 'boolean'],
        ];

        if ($request->hasFile('avatar')) {
            $rules['avatar'] = ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'];
        } elseif ($request->filled('avatar')) {
            $rules['avatar'] = ['nullable', 'string', 'max:500'];
        }

        $validated = $request->validate($rules);

        if (! empty($validated['phone']) && IdentityUniquenessService::isPhoneTaken($validated['phone'], $profile->user_id)) {
            return response()->json([
                'message' => 'Ce numéro de téléphone est déjà associé à un compte.',
                'errors' => ['phone' => ['Ce numéro de téléphone est déjà associé à un compte.']],
            ], 422);
        }

        $directData = array_intersect_key($validated, array_flip(['phone', 'is_available']));
        if ($directData !== []) {
            $this->profileService->updateNonSensitiveProfile($profile, $directData);
        }

        $sensitiveData = [];
        if (array_key_exists('bio', $validated)) {
            $sensitiveData['bio'] = $validated['bio'];
        }
        if ($request->hasFile('avatar')) {
            $sensitiveData['avatar'] = $request->file('avatar');
        } elseif (array_key_exists('avatar', $validated)) {
            $sensitiveData['avatar'] = $validated['avatar'];
        }

        if ($sensitiveData !== []) {
            $result = $this->profileService->updateSensitiveProfile($profile, $sensitiveData);
            $profile->refresh();

            if (($result['status'] ?? null) === 'pending_verification') {
                return response()->json([
                    'message' => 'Vos modifications de profil ont été soumises à la validation administrative. Votre profil actuel reste inchangé jusqu\'à leur approbation.',
                    'status' => 'pending_verification',
                    'pending_changes' => $result['pending_changes'] ?? $profile->pending_data,
                    'profile' => $this->profileService->getDossier($profile),
                ]);
            }
        }

        return response()->json([
            'message' => 'Profil mis à jour avec succès.',
            'profile' => $this->profileService->getDossier($profile->fresh()),
        ]);
    }

    /**
     * Update sensitive information (identity, profession, services, bio, avatar).
     */
    public function updateSensitiveInfo(Request $request): JsonResponse
    {
        $profile = $this->getAuthenticatedProfile();

        $rules = [
            'first_name' => ['nullable', 'string', 'max:255'],
            'firstName' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'lastName' => ['nullable', 'string', 'max:255'],
            'sexe' => ['nullable', 'string', 'in:M,F,Autre'],
            'id_number' => ['nullable', 'string', 'max:100'],
            'ID' => ['nullable', 'string', 'max:100'],
            'profession_id' => ['nullable', 'integer', 'exists:professions,id'],
            'services' => ['nullable', 'array'],
            'services.*' => ['integer', 'exists:services,id'],
            'bio' => ['nullable', 'string', 'max:2000'],
        ];

        if ($request->hasFile('avatar')) {
            $rules['avatar'] = ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'];
        } elseif ($request->filled('avatar')) {
            $rules['avatar'] = ['nullable', 'string', 'max:500'];
        }

        $validated = $request->validate($rules);

        if ($request->hasFile('avatar')) {
            $validated['avatar'] = $request->file('avatar');
        }

        $cinInput = $validated['id_number'] ?? $validated['ID'] ?? null;
        if (! empty($cinInput) && IdentityUniquenessService::isCinTaken($cinInput, $profile->user_id)) {
            return response()->json([
                'message' => 'Ce numéro de CIN est déjà associé à un compte.',
                'errors' => ['id_number' => ['Ce numéro de CIN est déjà associé à un compte.']],
            ], 422);
        }

        $result = $this->profileService->updateSensitiveProfile($profile, $validated);

        return response()->json($result);
    }

    /**
     * Toggle availability for missions.
     */
    public function updateAvailability(Request $request): JsonResponse
    {
        $profile = $this->getAuthenticatedProfile();

        $validated = $request->validate([
            'is_available' => ['required', 'boolean'],
        ]);

        $this->profileService->updateNonSensitiveProfile($profile, [
            'is_available' => $validated['is_available'],
        ]);

        return response()->json([
            'message' => 'Disponibilité mise à jour.',
            'is_available' => (bool) $profile->is_available,
            'is_validated' => $profile->isValidated(),
            'is_eligible' => $profile->isEligible(),
        ]);
    }

    /**
     * Save the professional's last known device location.
     *
     * This is operational data reported by the mobile app (not a profile
     * edit), so it is written directly without the review flow and stamped
     * with server time.
     */
    public function updateLocation(Request $request): JsonResponse
    {
        $profile = $this->getAuthenticatedProfile();

        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0'],
        ]);

        $profile->forceFill([
            'last_latitude' => (float) $validated['latitude'],
            'last_longitude' => (float) $validated['longitude'],
            'last_location_accuracy' => isset($validated['accuracy']) ? (float) $validated['accuracy'] : null,
            'last_location_at' => now(),
        ])->save();

        return response()->json([
            'message' => 'Position enregistrée.',
            'last_latitude' => $profile->last_latitude,
            'last_longitude' => $profile->last_longitude,
            'last_location_accuracy' => $profile->last_location_accuracy,
            'last_location_at' => $profile->last_location_at?->toIso8601String(),
        ]);
    }

    /**
     * Upload or replace a document.
     */
    public function uploadDocument(Request $request): JsonResponse
    {
        $profile = $this->getAuthenticatedProfile();

        $uploadMax = ini_get('upload_max_filesize') ?: '5M';
        $postMax = ini_get('post_max_size') ?: '8M';

        // Detect when the request body exceeded PHP's post_max_size (both POST and FILES become empty)
        if (
            empty($request->all()) &&
            empty($request->allFiles()) &&
            (int) $request->header('Content-Length', '0') > 0
        ) {
            $msg = "Le fichier est trop volumineux et dépasse la limite serveur ({$postMax}). Veuillez le compresser ou choisir un fichier plus léger.";

            return response()->json([
                'message' => $msg,
                'errors' => ['file' => [$msg]],
            ], 422);
        }

        // Inspect PHP upload error codes before Laravel's generic "The file failed to upload."
        $rawFile = $request->file('file');
        if ($rawFile instanceof UploadedFile && ! $rawFile->isValid()) {
            $msg = match ($rawFile->getError()) {
                UPLOAD_ERR_INI_SIZE => "Le fichier dépasse la taille maximale autorisée par le serveur ({$uploadMax}). Veuillez le compresser ou choisir un fichier plus léger.",
                UPLOAD_ERR_FORM_SIZE => 'Le fichier dépasse la taille maximale autorisée (10 Mo).',
                UPLOAD_ERR_PARTIAL => 'Le téléversement du fichier a été interrompu. Veuillez vérifier votre connexion et réessayer.',
                UPLOAD_ERR_NO_FILE => 'Aucun fichier n\'a été reçu. Veuillez sélectionner un document à téléverser.',
                UPLOAD_ERR_NO_TMP_DIR => 'Erreur serveur : répertoire temporaire de téléversement introuvable.',
                UPLOAD_ERR_CANT_WRITE => 'Erreur serveur : impossible d\'écrire le fichier sur le disque.',
                UPLOAD_ERR_EXTENSION => 'Le téléversement a été bloqué par une extension PHP du serveur.',
                default => "Le transfert du fichier a échoué (code erreur {$rawFile->getError()}). Veuillez réessayer avec un autre fichier.",
            };

            return response()->json([
                'message' => $msg,
                'errors' => ['file' => [$msg]],
            ], 422);
        }

        $validated = $request->validate([
            'profession_document_id' => ['required', 'integer', 'exists:profession_documents,id'],
            'file' => ['required', 'file', 'max:10240'], // 10MB max
        ], [
            'profession_document_id.required' => 'Veuillez sélectionner le type de document à téléverser.',
            'profession_document_id.integer' => 'L\'identifiant du type de document est invalide.',
            'profession_document_id.exists' => 'Le type de document sélectionné est introuvable.',
            'file.required' => 'Veuillez sélectionner un fichier à téléverser.',
            'file.file' => 'Le fichier envoyé est invalide ou corrompu. Veuillez sélectionner un autre fichier.',
            'file.uploaded' => "Le fichier n'a pas pu être transféré (taille maximale serveur : {$uploadMax}). Veuillez réduire sa taille ou réessayer.",
            'file.max' => 'Le fichier est trop volumineux. La taille maximale autorisée est de 10 Mo.',
        ]);

        $document = $this->profileService->uploadDocument(
            $profile,
            (int) $validated['profession_document_id'],
            $request->file('file')
        );

        return response()->json([
            'message' => 'Document téléversé avec succès. Il est en attente de vérification administrative.',
            'document' => [
                'id' => $document->id,
                'profession_document_id' => $document->profession_document_id,
                'original_name' => $document->original_name,
                'url' => $document->url,
                'status' => $document->status->value,
                'rejection_reason' => $document->rejection_reason,
            ],
        ], 201);
    }

    /**
     * Submit completed dossier for verification.
     */
    public function submit(): JsonResponse
    {
        $profile = $this->getAuthenticatedProfile();

        $result = $this->profileService->submitDossier($profile);

        return response()->json($result);
    }

    /**
     * Securely download or view uploaded document.
     */
    public function downloadDocument(int $documentId): StreamedResponse
    {
        $profile = $this->getAuthenticatedProfile();

        /** @var ProfessionalDocument $document */
        $document = $profile->documents()->findOrFail($documentId);

        return $document->fileResponse();
    }

    /**
     * Generate an OTP + signed verification URL and send the verification email.
     */
    protected function sendVerificationEmail(User $user, ?ProfessionalProfile $profile): void
    {
        $otpCode = $user->generateEmailVerificationCode(15);
        $verificationUrl = ProfessionalRegisteredMail::buildVerificationUrl($user, 15);

        try {
            Mail::to($user->email)->queue(
                new ProfessionalRegisteredMail($user, $profile, $otpCode, $verificationUrl)
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to queue professional verification email', [
                'user_id' => $user->id,
                'email' => $user->email,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Verify a professional's email address using the 6-digit OTP code.
     */
    public function verifyEmailCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['nullable', 'email'],
            'code' => ['required', 'digits:6'],
        ]);

        /** @var User|null $user */
        $user = Auth::guard('api')->user();
        if (! $user && ! empty($validated['email'])) {
            $user = User::where('email', $validated['email'])->first();
        }

        if (! $user) {
            return response()->json([
                'message' => 'Compte introuvable.',
            ], 404);
        }

        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'message' => 'Votre adresse email est déjà vérifiée.',
                'email_verified' => true,
            ]);
        }

        if (
            empty($user->email_verification_code) ||
            ! hash_equals((string) $user->email_verification_code, (string) $validated['code'])
        ) {
            return response()->json([
                'message' => 'Code de vérification invalide.',
            ], 422);
        }

        if (
            ! $user->email_verification_code_expires_at ||
            $user->email_verification_code_expires_at->isPast()
        ) {
            return response()->json([
                'message' => 'Ce code de vérification a expiré. Veuillez en demander un nouveau.',
            ], 422);
        }

        $user->forceFill([
            'email_verified_at' => now(),
            'email_verification_code' => null,
            'email_verification_code_expires_at' => null,
        ])->save();

        return response()->json([
            'message' => 'Adresse email vérifiée avec succès.',
            'email_verified' => true,
        ]);
    }

    /**
     * Verify a professional's email address via signed URL clicked in the email.
     */
    public function verifyEmailLink(Request $request, int $id, string $hash): JsonResponse|View
    {
        /** @var User|null $user */
        $user = User::find($id);
        $loginUrl = rtrim((string) config('app.frontend_url'), '/').'/login';

        $hasValidSignature = $request->hasValidRelativeSignature() || $request->hasValidSignature();

        if (! $user || ! $hasValidSignature || ! hash_equals(sha1($user->email), $hash)) {
            $errorMsg = 'Ce lien de vérification est invalide ou a expiré. Veuillez demander un nouveau code.';
            if ($request->wantsJson()) {
                return response()->json(['message' => $errorMsg, 'email_verified' => false], 403);
            }

            return view('emails.email-verified', [
                'verified' => false,
                'message' => $errorMsg,
                'loginUrl' => $loginUrl,
            ]);
        }

        if (! $user->hasVerifiedEmail()) {
            $user->forceFill([
                'email_verified_at' => now(),
                'email_verification_code' => null,
                'email_verification_code_expires_at' => null,
            ])->save();
        }

        $successMsg = 'Votre adresse email a bien été vérifiée. Vous pouvez maintenant accéder à votre espace professionnel Clinigoo.';

        if ($request->wantsJson()) {
            return response()->json([
                'message' => $successMsg,
                'email_verified' => true,
            ]);
        }

        return view('emails.email-verified', [
            'verified' => true,
            'message' => $successMsg,
            'loginUrl' => $loginUrl,
        ]);
    }

    /**
     * Resend a fresh 6-digit OTP and verification link to the professional.
     */
    public function resendVerificationEmail(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['nullable', 'email'],
        ]);

        /** @var User|null $user */
        $user = Auth::guard('api')->user();
        if (! $user && ! empty($validated['email'])) {
            $user = User::where('email', $validated['email'])->first();
        }

        if (! $user) {
            return response()->json([
                'message' => 'Compte introuvable.',
            ], 404);
        }

        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'message' => 'Votre adresse email est déjà vérifiée.',
                'email_verified' => true,
            ]);
        }

        $profile = $user->professionalProfile()->with('profession')->first();
        if (! $profile) {
            $profile = new ProfessionalProfile([
                'first_name' => $user->name,
                'last_name' => '',
            ]);
        }

        $this->sendVerificationEmail($user, $profile);

        return response()->json([
            'message' => 'Un nouveau code et lien de vérification ont été envoyés à votre adresse email.',
        ]);
    }

    /**
     * Check whether a professional's email address has been verified.
     */
    public function verificationStatus(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['nullable', 'email'],
        ]);

        /** @var User|null $user */
        $user = Auth::guard('api')->user();
        if (! $user && ! empty($validated['email'])) {
            $user = User::whereRaw('LOWER(TRIM(email)) = ?', [strtolower(trim($validated['email']))])->first();
        }

        if (! $user) {
            return response()->json([
                'message' => 'Compte introuvable.',
                'email_verified' => false,
            ], 404);
        }

        return response()->json([
            'email' => $user->email,
            'email_verified' => (bool) $user->hasVerifiedEmail(),
        ]);
    }

    /**
     * Subscribe the authenticated professional to a subscription plan & billing duration.
     * Activates immediately (payment integration pending).
     */
    public function subscribe(Request $request): JsonResponse
    {
        $profile = $this->getAuthenticatedProfile();

        if (! $profile->isValidated()) {
            return response()->json([
                'message' => 'Votre compte professionnel doit être validé avant de choisir un plan.',
            ], 403);
        }

        $professionId = $profile->profession_id;

        $validated = $request->validate([
            'subscription_plan_id' => ['required', 'integer', 'exists:subscription_plans,id'],
            'duration' => ['required', 'string', 'in:month,3_months,year'],
        ]);

        /** @var SubscriptionPlan|null $plan */
        $plan = SubscriptionPlan::with('professions:id,name')
            ->where('is_active', true)
            ->where('id', $validated['subscription_plan_id'])
            ->first();

        if (! $plan) {
            return response()->json([
                'message' => 'Ce plan n\'est plus disponible.',
            ], 422);
        }

        if (
            $professionId
            && $plan->professions->isNotEmpty()
            && ! $plan->professions->contains('id', (int) $professionId)
        ) {
            return response()->json([
                'message' => 'Ce plan n\'est pas disponible pour votre profession.',
            ], 422);
        }

        $duration = $validated['duration'];
        $startedAt = now();
        $expiresAt = ProfessionalSubscription::computeExpiresAt($startedAt, $duration);
        $price = ProfessionalSubscription::priceForDuration($plan, $duration);

        /** @var ProfessionalSubscription $subscription */
        $subscription = DB::transaction(function () use ($profile, $plan, $duration, $price, $startedAt, $expiresAt) {
            // Cancel any prior active subscription before activating the new one
            $profile->subscriptions()
                ->where('status', ProfessionalSubscription::STATUS_ACTIVE)
                ->update([
                    'status' => ProfessionalSubscription::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                ]);

            $sub = ProfessionalSubscription::create([
                'professional_profile_id' => $profile->id,
                'subscription_plan_id' => $plan->id,
                'duration' => $duration,
                'price' => $price,
                'status' => ProfessionalSubscription::STATUS_ACTIVE,
                'starts_at' => $startedAt,
                'expires_at' => $expiresAt,
            ]);

            $profile->syncSubscriptionSummary($sub);

            return $sub;
        });

        $subscription->load('plan');

        return response()->json([
            'message' => 'Abonnement activé avec succès.',
            'has_active_subscription' => true,
            'subscription' => [
                'id' => $subscription->id,
                'status' => $subscription->status,
                'plan' => $plan,
                'duration' => $subscription->duration,
                'price' => (float) $subscription->price,
                'started_at' => $subscription->starts_at?->toIso8601String(),
                'expires_at' => $subscription->expires_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * Get the authenticated professional's current subscription status and history.
     */
    public function currentSubscription(): JsonResponse
    {
        $profile = $this->getAuthenticatedProfile();
        $profile->load(['subscriptions.plan', 'latestSubscription.plan']);

        $latest = $profile->latestSubscription;
        $daysRemaining = null;
        if ($latest && $latest->isCurrentlyActive() && $latest->expires_at) {
            $daysRemaining = max(0, (int) now()->diffInDays($latest->expires_at, false));
        }

        return response()->json([
            'has_active_subscription' => $profile->hasActiveSubscription(),
            'subscription_status' => $profile->subscription_status,
            'current' => $latest ? [
                'id' => $latest->id,
                'status' => $profile->subscription_status,
                'duration' => $latest->duration,
                'price' => (float) $latest->price,
                'starts_at' => $latest->starts_at?->toIso8601String(),
                'expires_at' => $latest->expires_at?->toIso8601String(),
                'days_remaining' => $daysRemaining,
                'plan' => $latest->plan ? [
                    'id' => $latest->plan->id,
                    'name' => $latest->plan->name,
                    'description' => $latest->plan->description,
                    'features' => $latest->plan->features ?? [],
                ] : null,
            ] : null,
            'history' => $profile->subscriptions->map(fn (ProfessionalSubscription $s) => [
                'id' => $s->id,
                'status' => $s->status,
                'duration' => $s->duration,
                'price' => (float) $s->price,
                'starts_at' => $s->starts_at?->toIso8601String(),
                'expires_at' => $s->expires_at?->toIso8601String(),
                'plan_name' => $s->plan?->name,
            ])->values()->all(),
        ]);
    }
}
