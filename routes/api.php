<?php

use App\Http\Controllers\Admin\AuthController as AdminAuthController;
use App\Http\Controllers\Admin\CareRequestController as AdminCareRequestController;
use App\Http\Controllers\Admin\CityController as AdminCityController;
use App\Http\Controllers\Admin\CollaboratorController as AdminCollaboratorController;
use App\Http\Controllers\Admin\PatientController as AdminPatientController;
use App\Http\Controllers\Admin\ProfessionalController as AdminProfessionalController;
use App\Http\Controllers\Admin\ProfessionalSubscriptionController as AdminSubscriptionController;
use App\Http\Controllers\Admin\ProfessionController as AdminProfessionController;
use App\Http\Controllers\Admin\ProfessionDocumentController as AdminProfessionDocumentController;
use App\Http\Controllers\Admin\ServiceController as AdminServiceController;
use App\Http\Controllers\Admin\SubscriptionPlanController as AdminSubscriptionPlanController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CityController;
use App\Http\Controllers\Api\Client\AddressController;
use App\Http\Controllers\Api\Client\BeneficiaryController;
use App\Http\Controllers\Api\Client\CareRequestController;
use App\Http\Controllers\Api\Client\ProfessionController as ClientProfessionController;
use App\Http\Controllers\Api\Client\ProfessionDocumentController as ClientProfessionDocumentController;
use App\Http\Controllers\Api\Client\ServiceController as ClientServiceController;
use App\Http\Controllers\Api\DeviceTokenController;
use App\Http\Controllers\Api\DocumentFileController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\ProfessionalCareRequestController;
use App\Http\Controllers\Api\ProfessionalController;
use App\Http\Controllers\Api\ProfessionalVisitController;
use App\Http\Controllers\Api\VisitChatController;
use App\Http\Controllers\Api\VisitReviewController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

// Public CORS-enabled avatar proxy so Flutter Web, mobile, and admin can load avatars reliably
Route::get('avatars/{path}', function (string $path) {
    $clean = ltrim($path, '/');
    if (
        $clean === ''
        || str_contains($clean, '..')
        || str_contains($clean, "\0")
        || ! str_starts_with($clean, 'professional_avatars/')
    ) {
        abort(404);
    }

    $disk = Storage::disk('public');
    if (! $disk->exists($clean)) {
        abort(404);
    }

    return response()->file($disk->path($clean), [
        'Access-Control-Allow-Origin' => '*',
        'Cross-Origin-Resource-Policy' => 'cross-origin',
        'Cache-Control' => 'public, max-age=86400',
    ]);
})->where('path', '.*');

// Private documents, reachable only through the temporary signed links of the API
Route::middleware('signed:relative')->prefix('documents')->group(function () {
    Route::get('professional/{document}', [DocumentFileController::class, 'professional'])
        ->name('api.documents.professional');
    Route::get('care-request/{document}', [DocumentFileController::class, 'careRequest'])
        ->name('api.documents.care-request');
});

// Auth Routes (Client / General)
Route::group([
    'prefix' => 'auth',
], function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:api-login');
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:api-register');
    Route::post('logout', [AuthController::class, 'logout'])->middleware('auth:api');
    Route::post('refresh', [AuthController::class, 'refresh']);
    Route::get('me', [AuthController::class, 'me'])->middleware('auth:api');
    Route::put('password', [AuthController::class, 'updatePassword'])->middleware(['auth:api', 'throttle:6,1']);
    Route::put('preferences', [AuthController::class, 'updatePreferences'])->middleware('auth:api');
    Route::get('profile', [AuthController::class, 'profile'])->middleware('auth:api');
    Route::put('profile', [AuthController::class, 'updateProfile'])->middleware('auth:api');
});

// Admin Auth Routes
Route::group([
    'prefix' => 'admin/auth',
], function () {
    Route::post('login', [AdminAuthController::class, 'login'])->middleware('throttle:api-login');
    Route::post('logout', [AdminAuthController::class, 'logout'])->middleware('auth:admin');
    Route::post('refresh', [AdminAuthController::class, 'refresh']);
    Route::get('me', [AdminAuthController::class, 'me'])->middleware('auth:admin');
    Route::get('profile', [AdminAuthController::class, 'profile'])->middleware('auth:admin');
    Route::put('profile', [AdminAuthController::class, 'updateProfile'])->middleware('auth:admin');
    Route::put('password', [AdminAuthController::class, 'updatePassword'])->middleware(['auth:admin', 'throttle:6,1']);
});

// Public Professional Registration & Status & Uniqueness
Route::post('public/professionals/check-unique', [ProfessionalController::class, 'checkUniqueness'])->middleware('throttle:api-lookup');
Route::post('professionals/check-unique', [ProfessionalController::class, 'checkUniqueness'])->middleware('throttle:api-lookup');
Route::post('public/professionals', [ProfessionalController::class, 'publicRegister'])->middleware('throttle:api-register');
Route::get('public/professionals/{id}', [ProfessionalController::class, 'publicShow'])->middleware('auth:api');
Route::post('professionals', [ProfessionalController::class, 'publicRegister'])->middleware('throttle:api-register');
Route::get('professionals/{id}', [ProfessionalController::class, 'publicShow'])->middleware('auth:api');
Route::post('professional/verify-email', [ProfessionalController::class, 'verifyEmailCode'])->middleware('throttle:api-verify-code');
Route::post('professional/resend-verification', [ProfessionalController::class, 'resendVerificationEmail'])->middleware('throttle:api-resend-code');
Route::post('professional/verification-status', [ProfessionalController::class, 'verificationStatus'])->middleware('throttle:api-lookup');
Route::get('professional/verify-email/{id}/{hash}', [ProfessionalController::class, 'verifyEmailLink'])
    ->name('api.professional.verify-email.link');

// Cities (Villes)
Route::get('public/cities', [CityController::class, 'index']);
Route::get('cities', [CityController::class, 'index']);

// Professional Dossier & Profile Routes
Route::group([
    'middleware' => ['auth:api'],
    'prefix' => 'professional',
], function () {
    Route::get('me', [ProfessionalController::class, 'dossier']);
    Route::get('dossier', [ProfessionalController::class, 'dossier']);
    // POST alias for profile: PHP does not parse multipart bodies on PUT requests,
    // so avatar uploads from mobile clients must use POST.
    Route::match(['put', 'post'], 'profile', [ProfessionalController::class, 'updateProfile']);
    Route::match(['put', 'post'], 'sensitive-info', [ProfessionalController::class, 'updateSensitiveInfo']);
    Route::put('availability', [ProfessionalController::class, 'updateAvailability']);
    Route::put('location', [ProfessionalController::class, 'updateLocation']);
    Route::post('documents', [ProfessionalController::class, 'uploadDocument']);
    Route::get('documents/{document}/download', [ProfessionalController::class, 'downloadDocument']);
    Route::post('submit', [ProfessionalController::class, 'submit']);
    Route::post('subscribe', [ProfessionalController::class, 'subscribe']);
    Route::get('subscription', [ProfessionalController::class, 'currentSubscription']);

    // Operational routes gated by an active subscription
    Route::middleware('active.subscription')->group(function () {
        // Professional Dashboard & Care Requests (Ping-pong negotiation)
        Route::get('dashboard', [ProfessionalCareRequestController::class, 'dashboard']);
        Route::get('care-requests', [ProfessionalCareRequestController::class, 'index']);
        Route::get('care-requests/{careRequest}', [ProfessionalCareRequestController::class, 'show']);
        Route::post('care-requests/{careRequest}/accept', [ProfessionalCareRequestController::class, 'accept']);
        Route::post('care-requests/{careRequest}/offers', [ProfessionalCareRequestController::class, 'makeOffer']);

        // Professional Visits
        Route::get('visits', [ProfessionalVisitController::class, 'index']);
        Route::get('visits/{visit}', [ProfessionalVisitController::class, 'show']);
        Route::put('visits/{visit}/status', [ProfessionalVisitController::class, 'updateStatus']);
    });
});

// Admin Professional Management Routes
Route::group([
    'middleware' => ['auth:admin'],
    'prefix' => 'admin/professionals',
], function () {
    Route::get('/', [AdminProfessionalController::class, 'index']);
    Route::get('{id}', [AdminProfessionalController::class, 'show']);
    Route::post('{id}/documents/{documentId}/verify', [AdminProfessionalController::class, 'verifyDocument']);
    Route::post('{id}/documents/{documentId}/allow-reupload', [AdminProfessionalController::class, 'allowDocumentReupload']);
    Route::post('{id}/verify', [AdminProfessionalController::class, 'verifyDossier']);
    Route::post('{id}/review-changes', [AdminProfessionalController::class, 'reviewSensitiveChanges']);
    Route::put('{id}/services', [AdminProfessionalController::class, 'updateServices']);
    Route::put('{id}/password', [AdminProfessionalController::class, 'updatePassword']);
    Route::get('{id}/history', [AdminProfessionalController::class, 'history']);
    Route::get('{id}/documents/{documentId}/download', [AdminProfessionalController::class, 'downloadDocument']);
});

// Admin Patients Routes
Route::group([
    'middleware' => ['auth:admin'],
    'prefix' => 'admin/patients',
], function () {
    Route::get('/', [AdminPatientController::class, 'index']);
    Route::post('/', [AdminPatientController::class, 'store']);
    Route::get('{id}', [AdminPatientController::class, 'show']);
    Route::match(['put', 'patch'], '{id}', [AdminPatientController::class, 'update']);
    Route::delete('{id}', [AdminPatientController::class, 'destroy']);
});

// Admin Collaborators Routes (administrator accounts)
Route::group([
    'middleware' => ['auth:admin'],
    'prefix' => 'admin/collaborators',
], function () {
    Route::get('/', [AdminCollaboratorController::class, 'index']);
    Route::post('/', [AdminCollaboratorController::class, 'store']);
    Route::get('{id}', [AdminCollaboratorController::class, 'show']);
    Route::match(['put', 'patch'], '{id}', [AdminCollaboratorController::class, 'update']);
    Route::delete('{id}', [AdminCollaboratorController::class, 'destroy']);
});

// Admin Services Routes
Route::group([
    'middleware' => ['auth:admin'],
    'prefix' => 'admin/services',
], function () {
    Route::get('/', [AdminServiceController::class, 'index']);
    Route::post('/', [AdminServiceController::class, 'store']);
    Route::get('{id}', [AdminServiceController::class, 'show']);
    Route::put('{id}', [AdminServiceController::class, 'update']);
    Route::delete('{id}', [AdminServiceController::class, 'destroy']);
});

// Admin Professions & Profession Documents Routes
Route::group([
    'middleware' => ['auth:admin'],
    'prefix' => 'admin',
], function () {
    // Profession Documents
    Route::get('profession-documents', [AdminProfessionDocumentController::class, 'index']);
    Route::post('profession-documents', [AdminProfessionDocumentController::class, 'store']);
    Route::get('profession-documents/{document}', [AdminProfessionDocumentController::class, 'show']);
    Route::put('profession-documents/{document}', [AdminProfessionDocumentController::class, 'update']);
    Route::delete('profession-documents/{document}', [AdminProfessionDocumentController::class, 'destroy']);

    // Professions
    Route::get('professions', [AdminProfessionController::class, 'index']);
    Route::post('professions', [AdminProfessionController::class, 'store']);
    Route::get('professions/{profession}', [AdminProfessionController::class, 'show']);
    Route::put('professions/{profession}', [AdminProfessionController::class, 'update']);
    Route::put('professions/{profession}/documents', [AdminProfessionController::class, 'updateDocuments']);
    Route::put('professions/{profession}/escalation-delays', [AdminProfessionController::class, 'updateEscalationDelays']);
    Route::delete('professions/{profession}', [AdminProfessionController::class, 'destroy']);

    // Cities (Villes)
    Route::get('cities', [AdminCityController::class, 'index']);
    Route::post('cities', [AdminCityController::class, 'store']);
    Route::match(['put', 'patch'], 'cities/{city}', [AdminCityController::class, 'update']);
    Route::delete('cities/{city}', [AdminCityController::class, 'destroy']);

    // Subscription Plans (Plans d'abonnement professionnels)
    Route::get('subscription-plans', [AdminSubscriptionPlanController::class, 'index']);
    Route::post('subscription-plans', [AdminSubscriptionPlanController::class, 'store']);
    Route::get('subscription-plans/{subscriptionPlan}', [AdminSubscriptionPlanController::class, 'show']);
    Route::match(['put', 'patch'], 'subscription-plans/{subscriptionPlan}', [AdminSubscriptionPlanController::class, 'update']);
    Route::delete('subscription-plans/{subscriptionPlan}', [AdminSubscriptionPlanController::class, 'destroy']);

    // Professional Subscriptions Management
    Route::get('subscriptions', [AdminSubscriptionController::class, 'index']);
    Route::post('subscriptions', [AdminSubscriptionController::class, 'store']);
    Route::put('subscriptions/{subscription}/status', [AdminSubscriptionController::class, 'updateStatus']);
    Route::delete('subscriptions/{subscription}', [AdminSubscriptionController::class, 'destroy']);

    // Care Requests (Demandes de soins)
    Route::get('care-requests', [AdminCareRequestController::class, 'index']);
    Route::get('care-requests/status-counts', [AdminCareRequestController::class, 'statusCounts']);
    Route::get('care-requests/{id}', [AdminCareRequestController::class, 'show']);
    Route::put('care-requests/{id}/status', [AdminCareRequestController::class, 'updateStatus']);
    Route::delete('care-requests/{id}', [AdminCareRequestController::class, 'destroy']);
});

// Public Subscription Plans
Route::get('subscription-plans', [AdminSubscriptionPlanController::class, 'publicIndex']);
Route::get('public/subscription-plans', [AdminSubscriptionPlanController::class, 'publicIndex']);

// Public Professions & Documents Routes
Route::get('professions', [ClientProfessionController::class, 'index']);
Route::get('professions/{profession}', [ClientProfessionController::class, 'show']);
Route::get('profession-documents', [ClientProfessionDocumentController::class, 'index']);
Route::get('profession-documents/{document}', [ClientProfessionDocumentController::class, 'show']);
Route::get('professions/{profession}/documents', [ClientProfessionDocumentController::class, 'getDocumentsByProfession']);
Route::get('professions/{profession}/services', [ClientProfessionController::class, 'getProfessionServices']);

Route::group(['prefix' => 'public'], function () {
    Route::get('professions', [ClientProfessionController::class, 'index']);
    Route::get('professions/{profession}', [ClientProfessionController::class, 'show']);
    Route::get('profession-documents', [ClientProfessionDocumentController::class, 'index']);
    Route::get('profession-documents/{document}', [ClientProfessionDocumentController::class, 'show']);
    Route::get('professions/{profession}/documents', [ClientProfessionDocumentController::class, 'getDocumentsByProfession']);
    Route::get('professions/{profession}/services', [ClientProfessionController::class, 'getProfessionServices']);
});

// Authenticated Client Routes
Route::middleware('auth:api')->group(function () {
    Route::get('services/recent', [ClientServiceController::class, 'recent']);
    Route::apiResource('services', ClientServiceController::class)->only('index', 'show');
    Route::apiResource('addresses', AddressController::class);
    Route::apiResource('beneficiaries', BeneficiaryController::class);
    Route::apiResource('care-requests', CareRequestController::class)->except('destroy');
    Route::post('care-requests/{careRequest}/offers/{offer}/accept', [CareRequestController::class, 'acceptOffer']);
    Route::post('care-requests/{careRequest}/offers/{offer}/refuse', [CareRequestController::class, 'refuseOffer']);

    // Visit Chat (shared between patient and assigned professional while visit is open)
    Route::get('visits/{visit}/messages', [VisitChatController::class, 'index']);
    Route::post('visits/{visit}/messages', [VisitChatController::class, 'store']);

    // Visit Reviews (shared between patient and professional after visit is completed)
    Route::post('visits/{visit}/review', [VisitReviewController::class, 'store']);
    Route::get('client/visits/pending-review', [VisitReviewController::class, 'pendingForPatient']);

    // In-app Notifications (shared between patient and professional)
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::patch('notifications', [NotificationController::class, 'markAllRead']);
    Route::post('notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::patch('notifications/{notification}', [NotificationController::class, 'markRead']);
    Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead']);

    // Push notifications (Firebase Cloud Messaging) device registration
    Route::post('device-tokens', [DeviceTokenController::class, 'store']);
    Route::delete('device-tokens', [DeviceTokenController::class, 'destroy']);

    // Real-time Broadcasting (Laravel Reverb) for JWT-authenticated mobile clients
    Route::post('broadcasting/auth', function (Request $request) {
        return Broadcast::auth($request);
    });
    Route::get('realtime/config', function () {
        $driver = config('broadcasting.default');
        $reverb = config('broadcasting.connections.reverb', []);
        $options = $reverb['options'] ?? [];
        $key = $reverb['key'] ?? null;

        return response()->json([
            'enabled' => $driver === 'reverb' && ! empty($key),
            'key' => $key,
            'host' => $options['host'] ?? 'localhost',
            'port' => (int) ($options['port'] ?? 8080),
            'scheme' => $options['scheme'] ?? 'http',
            'auth_endpoint' => '/api/broadcasting/auth',
        ]);
    });

    Route::get('user', function (Request $request) {
        return $request->user();
    });
});
