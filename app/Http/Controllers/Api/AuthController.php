<?php

namespace App\Http\Controllers\Api;

use App\Enums\HealthcareProfession;
use App\Enums\UserType;
use App\Http\Controllers\Controller;
use App\Mail\ProfessionalRegisteredMail;
use App\Models\PatientProfile;
use App\Models\Profession;
use App\Models\ProfessionalProfile;
use App\Models\User;
use App\Models\Visit;
use App\Services\IdentityUniquenessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * Register a new user and get a JWT.
     */
    public function register(Request $request): JsonResponse
    {
        if ($request->filled('email')) {
            $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        }
        if ($request->filled('profile_email')) {
            $request->merge(['profile_email' => mb_strtolower(trim((string) $request->input('profile_email')))]);
        }

        $validated = $request->validate([
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'min:8'],
            'role' => ['nullable', 'string', Rule::in(UserType::publicValues())],
            'type' => ['nullable', 'string', Rule::in(UserType::publicValues())],
            'profession' => ['nullable'],

            'first_name' => ['nullable', 'string'],
            'last_name' => ['nullable', 'string'],
            'firstName' => ['nullable', 'string'],
            'lastName' => ['nullable', 'string'],
            'sexe' => ['nullable', 'string'],
            'gender' => ['nullable', 'string'],

            'birthDay' => ['nullable', 'date'],
            'birthday' => ['nullable', 'date'],
            'date_of_birth' => ['nullable', 'date'],
            'phone' => ['nullable', 'string'],
            'city' => ['nullable', 'string'],
            'profile_email' => ['nullable', 'email'],
            'target' => ['nullable', 'string'],

            // Professional Profile fields
            'id_number' => ['nullable', 'string'],
            'ID' => ['nullable', 'string'],
            'cin' => ['nullable', 'string'],
            'professional_id' => ['nullable', 'string'],
            'profession_id' => ['nullable'],
            'services' => ['nullable', 'array'],
            'services.*' => ['integer', 'exists:services,id'],
        ]);

        // Enforce global uniqueness of email, phone, and CIN across all patients and professionals
        $uniquenessErrors = [];
        if (IdentityUniquenessService::isEmailTaken($validated['email'])) {
            $uniquenessErrors['email'] = ['Cette adresse email est déjà associée à un compte.'];
        }
        if (! empty($validated['profile_email']) && IdentityUniquenessService::isEmailTaken($validated['profile_email'])) {
            $uniquenessErrors['profile_email'] = ['Cette adresse email est déjà associée à un compte.'];
        }
        if (! empty($validated['phone']) && IdentityUniquenessService::isPhoneTaken($validated['phone'])) {
            $uniquenessErrors['phone'] = ['Ce numéro de téléphone est déjà associé à un compte.'];
        }
        $rawCin = $validated['id_number'] ?? $validated['ID'] ?? $validated['cin'] ?? $validated['professional_id'] ?? null;
        if (! empty($rawCin) && IdentityUniquenessService::isCinTaken($rawCin)) {
            $uniquenessErrors['id_number'] = ['Ce numéro de CIN est déjà associé à un compte.'];
            $uniquenessErrors['cin'] = ['Ce numéro de CIN est déjà associé à un compte.'];
        }
        if (! empty($uniquenessErrors)) {
            throw ValidationException::withMessages($uniquenessErrors);
        }

        $firstName = $validated['firstName'] ?? $validated['first_name'] ?? '';
        $lastName = $validated['lastName'] ?? $validated['last_name'] ?? '';
        $fullName = trim("{$firstName} {$lastName}") ?: $validated['email'];

        $rawType = $validated['type'] ?? $validated['role'] ?? null;
        $type = $rawType ? UserType::from($rawType) : UserType::Patient;

        $rawProfession = $validated['profession'] ?? $validated['profession_id'] ?? null;
        $professionEnum = null;
        $professionId = null;

        if ($rawProfession !== null && $rawProfession !== '') {
            $professionEnum = HealthcareProfession::fromInput($rawProfession);
            if ($professionEnum === null) {
                throw ValidationException::withMessages([
                    'profession_id' => ['Veuillez sélectionner une des 6 professions de santé autorisées.'],
                ]);
            }

            $professionModel = Profession::where('slug', $professionEnum->value)->first();
            $professionId = $professionModel?->id;
        }

        $profession = $professionEnum?->value;
        $sexe = $validated['sexe'] ?? $validated['gender'] ?? null;
        $birthday = $validated['birthday'] ?? $validated['birthDay'] ?? $validated['date_of_birth'] ?? null;

        $user = User::create([
            'name' => $fullName,
            'email' => $validated['email'],
            'type' => $type,
            'profession' => $profession,
            'password' => Hash::make($validated['password']),
        ]);

        // Create corresponding profile if details provided or default
        if ($user->isPatient()) {
            $user->patientProfile()->create([
                'first_name' => $firstName ?? '',
                'last_name' => $lastName ?? '',
                'birthday' => $birthday,
                'sexe' => $sexe,
                'phone' => $validated['phone'] ?? null,
                'email' => $validated['profile_email'] ?? $validated['email'],
            ]);

            $target = strtolower(trim((string) ($validated['target'] ?? $validated['account_target'] ?? '')));
            if ($target === 'myself') {
                $user->beneficiaries()->create([
                    'first_name' => $firstName ?? '',
                    'last_name' => $lastName ?? '',
                    'relationship' => 'self',
                    'gender' => $sexe,
                    'date_of_birth' => $birthday,
                    'phone' => $validated['phone'] ?? null,
                    'is_default' => true,
                ]);
            }
        } elseif ($user->isProfessional()) {
            $proId = $validated['id_number'] ?? $validated['ID'] ?? $validated['professional_id'] ?? null;
            /** @var ProfessionalProfile $proProfile */
            $proProfile = $user->professionalProfile()->create([
                'first_name' => $firstName ?? '',
                'last_name' => $lastName ?? '',
                'sexe' => $sexe,
                'birthday' => $birthday,
                'phone' => $validated['phone'] ?? null,
                'city' => $validated['city'] ?? null,
                'id_number' => $proId,
                'profession_id' => $professionId,
            ]);

            if (isset($validated['services']) && is_array($validated['services'])) {
                $proProfile->services()->sync($validated['services']);
            }

            $proProfile->loadMissing('profession');
            $otpCode = $user->generateEmailVerificationCode(15);
            $verificationUrl = ProfessionalRegisteredMail::buildVerificationUrl($user, 15);

            try {
                Mail::to($user->email)->queue(
                    new ProfessionalRegisteredMail($user, $proProfile, $otpCode, $verificationUrl)
                );
            } catch (\Throwable $e) {
                Log::warning('Failed to queue professional verification email', [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $token = Auth::guard('api')->login($user);

        return $this->respondWithToken((string) $token);
    }

    /**
     * Get a JWT via given credentials.
     */
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        $email = mb_strtolower(trim((string) $credentials['email']));

        /** @var User|null $user */
        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();

        if (! $user || ! Hash::check((string) $credentials['password'], (string) $user->password)) {
            return response()->json([
                'message' => 'Identifiants incorrects. Veuillez vérifier votre adresse email et votre mot de passe.',
                'error' => 'Identifiants incorrects. Veuillez vérifier votre adresse email et votre mot de passe.',
            ], 401);
        }

        if ($user->isProfessional() && ! $user->hasVerifiedEmail()) {
            $profile = $user->professionalProfile()->with('profession')->first();
            $otpCode = $user->generateEmailVerificationCode(15);
            $verificationUrl = ProfessionalRegisteredMail::buildVerificationUrl($user, 15);

            try {
                Mail::to($user->email)->queue(
                    new ProfessionalRegisteredMail($user, $profile, $otpCode, $verificationUrl)
                );
            } catch (\Throwable $e) {
                Log::warning('Failed to queue professional verification email on login', [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'error' => $e->getMessage(),
                ]);
            }

            return response()->json([
                'message' => 'Votre adresse email n\'est pas encore vérifiée. Un nouveau code de vérification vient de vous être envoyé.',
                'code' => 'EMAIL_NOT_VERIFIED',
                'email_verified' => false,
                'email' => $user->email,
            ], 403);
        }

        $token = Auth::guard('api')->login($user);

        return $this->respondWithToken((string) $token);
    }

    /**
     * Get the authenticated User with their profile.
     */
    public function me(): JsonResponse
    {
        /** @var User|null $user */
        $user = Auth::guard('api')->user();

        if ($user) {
            $user->loadMissing([
                'patientProfile',
                'professionalProfile.profession',
                'professionalProfile.subscriptionPlan',
                'professionalProfile.services',
            ]);
            $user->setAttribute('email_verified', (bool) $user->hasVerifiedEmail());
            if ($user->isProfessional()) {
                $activeVisitId = Visit::where('professional_id', $user->id)
                    ->where('status', Visit::STATUS_IN_PROGRESS)
                    ->value('id');
                $user->setAttribute('active_in_progress_visit_id', $activeVisitId);
            }
        }

        return response()->json($user);
    }

    /**
     * Log the user out (Invalidate the token).
     */
    public function logout(): JsonResponse
    {
        Auth::guard('api')->logout();

        return response()->json(['message' => 'Déconnexion réussie.']);
    }

    /**
     * Refresh a token.
     */
    public function refresh(): JsonResponse
    {
        try {
            /** @var string $token */
            $token = Auth::guard('api')->refresh();

            return $this->respondWithToken($token);
        } catch (\Throwable $e) {
            return response()->json([
                'error' => 'Session expirée ou token invalide.',
                'message' => $e->getMessage(),
            ], 401);
        }
    }

    /**
     * Get the authenticated user's specific profile.
     */
    public function profile(): JsonResponse
    {
        /** @var User|null $user */
        $user = Auth::guard('api')->user();

        if (! $user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        return response()->json([
            'type' => $user->type?->value,
            'profile' => $user->profile,
        ]);
    }

    /**
     * Update the authenticated user's profile.
     */
    public function updateProfile(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = Auth::guard('api')->user();

        if (! $user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        if ($user->isPatient()) {
            $validated = $request->validate([
                'first_name' => ['nullable', 'string', 'max:255'],
                'firstName' => ['nullable', 'string', 'max:255'],
                'last_name' => ['nullable', 'string', 'max:255'],
                'lastName' => ['nullable', 'string', 'max:255'],
                'birthday' => ['nullable', 'date'],
                'sexe' => ['nullable', 'string', 'max:50'],
                'phone' => ['nullable', 'string', 'max:50'],
                'email' => ['nullable', 'email', 'max:255'],
            ]);

            $uniquenessErrors = [];
            if (! empty($validated['phone']) && IdentityUniquenessService::isPhoneTaken($validated['phone'], $user->id)) {
                $uniquenessErrors['phone'] = ['Ce numéro de téléphone est déjà associé à un compte.'];
            }
            if (! empty($validated['email']) && IdentityUniquenessService::isEmailTaken($validated['email'], $user->id)) {
                $uniquenessErrors['email'] = ['Cette adresse email est déjà associée à un compte.'];
            }
            if (! empty($uniquenessErrors)) {
                throw ValidationException::withMessages($uniquenessErrors);
            }

            $firstName = $validated['first_name'] ?? $validated['firstName'] ?? null;
            $lastName = $validated['last_name'] ?? $validated['lastName'] ?? null;

            $profileData = array_filter([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'birthday' => $validated['birthday'] ?? null,
                'sexe' => $validated['sexe'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'email' => $validated['email'] ?? null,
            ], fn ($val) => ! is_null($val));

            /** @var PatientProfile $profile */
            $profile = $user->patientProfile()->updateOrCreate(
                ['user_id' => $user->id],
                $profileData
            );

            return response()->json([
                'message' => 'Profil patient mis à jour avec succès.',
                'profile' => $profile,
            ]);
        }

        if ($user->isProfessional()) {
            $validated = $request->validate([
                'first_name' => ['nullable', 'string', 'max:255'],
                'firstName' => ['nullable', 'string', 'max:255'],
                'last_name' => ['nullable', 'string', 'max:255'],
                'lastName' => ['nullable', 'string', 'max:255'],
                'sexe' => ['nullable', 'string', 'max:50'],
                'id_number' => ['nullable', 'string', 'max:100'],
                'ID' => ['nullable', 'string', 'max:100'],
                'professional_id' => ['nullable', 'string', 'max:100'],
                'bio' => ['nullable', 'string', 'max:2000'],
                'avatar' => ['nullable', 'string', 'max:500'],
                'phone' => ['nullable', 'string', 'max:50'],
                'is_available' => ['nullable', 'boolean'],
            ]);

            $firstName = $validated['first_name'] ?? $validated['firstName'] ?? null;
            $lastName = $validated['last_name'] ?? $validated['lastName'] ?? null;
            $idNumber = $validated['id_number'] ?? $validated['ID'] ?? $validated['professional_id'] ?? null;

            $uniquenessErrors = [];
            if (! empty($validated['phone']) && IdentityUniquenessService::isPhoneTaken($validated['phone'], $user->id)) {
                $uniquenessErrors['phone'] = ['Ce numéro de téléphone est déjà associé à un compte.'];
            }
            if (! empty($idNumber) && IdentityUniquenessService::isCinTaken($idNumber, $user->id)) {
                $uniquenessErrors['id_number'] = ['Ce numéro de CIN est déjà associé à un compte.'];
            }
            if (! empty($uniquenessErrors)) {
                throw ValidationException::withMessages($uniquenessErrors);
            }

            $profileData = array_filter([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'sexe' => $validated['sexe'] ?? null,
                'id_number' => $idNumber,
                'bio' => $validated['bio'] ?? null,
                'avatar' => $validated['avatar'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'is_available' => $validated['is_available'] ?? null,
            ], fn ($val) => ! is_null($val));

            /** @var ProfessionalProfile $profile */
            $profile = $user->professionalProfile()->updateOrCreate(
                ['user_id' => $user->id],
                $profileData
            );

            return response()->json([
                'message' => 'Profil professionnel mis à jour avec succès.',
                'profile' => $profile,
            ]);
        }

        return response()->json([
            'message' => 'Aucun profil spécifique pour ce type d\'utilisateur.',
        ]);
    }

    /**
     * Update authenticated user's password.
     */
    public function updatePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8'],
        ]);

        /** @var User|null $user */
        $user = Auth::guard('api')->user();

        if (! $user || ! Hash::check($validated['current_password'], $user->password)) {
            return response()->json(['message' => 'Mot de passe actuel incorrect.'], 422);
        }

        $user->update([
            'password' => Hash::make($validated['password']),
        ]);

        return response()->json(['message' => 'Mot de passe modifié avec succès.']);
    }

    /**
     * Update authenticated user preferences (placeholder for client/frontend config).
     */
    public function updatePreferences(Request $request): JsonResponse
    {
        return response()->json([
            'message' => 'Préférences mises à jour.',
        ]);
    }

    /**
     * Get the token array structure.
     */
    protected function respondWithToken(string $token): JsonResponse
    {
        return response()->json([
            'access_token' => $token,
            'token_type' => 'bearer',
            'expires_in' => Auth::guard('api')->factory()->getTTL() * 60,
        ]);
    }
}
