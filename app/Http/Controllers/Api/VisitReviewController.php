<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class VisitReviewController extends Controller
{
    /**
     * Submit a rating & optional review for a completed visit.
     * Both the patient (rating the professional & visit) and the professional
     * (rating the client & visit) use this endpoint.
     */
    public function store(Request $request, Visit $visit): JsonResponse
    {
        /** @var User|null $user */
        $user = Auth::guard('api')->user();
        if (! $user) {
            return response()->json(['message' => 'Non authentifié.'], 401);
        }

        if ($user->id === $visit->professional_id) {
            $reviewerRole = VisitReview::ROLE_PROFESSIONAL;
            $revieweeId = $visit->patient_id;
        } elseif ($user->id === $visit->patient_id) {
            $reviewerRole = VisitReview::ROLE_PATIENT;
            $revieweeId = $visit->professional_id;
        } else {
            return response()->json([
                'message' => 'Accès refusé à cette visite.',
            ], 403);
        }

        if ($visit->status !== Visit::STATUS_COMPLETED) {
            return response()->json([
                'message' => 'Vous ne pouvez évaluer qu\'une visite terminée.',
            ], 422);
        }

        $alreadyExists = VisitReview::where('visit_id', $visit->id)
            ->where('reviewer_role', $reviewerRole)
            ->exists();

        if ($alreadyExists) {
            return response()->json([
                'message' => 'Vous avez déjà évalué cette visite.',
            ], 409);
        }

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1500'],
        ], [
            'rating.required' => 'Veuillez sélectionner une note entre 1 et 5 étoiles.',
            'rating.min' => 'La note minimale est de 1 étoile.',
            'rating.max' => 'La note maximale est de 5 étoiles.',
        ]);

        $comment = isset($validated['comment']) ? trim($validated['comment']) : null;

        $review = VisitReview::create([
            'visit_id' => $visit->id,
            'reviewer_id' => $user->id,
            'reviewee_id' => $revieweeId,
            'reviewer_role' => $reviewerRole,
            'rating' => (int) $validated['rating'],
            'comment' => $comment !== '' ? $comment : null,
        ]);

        return response()->json([
            'message' => 'Merci pour votre évaluation !',
            'review' => [
                'id' => $review->id,
                'visit_id' => $review->visit_id,
                'reviewer_role' => $review->reviewer_role,
                'rating' => $review->rating,
                'comment' => $review->comment,
                'created_at' => $review->created_at?->toIso8601String(),
            ],
        ], 201);
    }

    /**
     * Return the most recent completed visit awaiting a patient rating (if any),
     * so the patient mobile app can automatically open the rating drawer on launch.
     */
    public function pendingForPatient(): JsonResponse
    {
        /** @var User|null $user */
        $user = Auth::guard('api')->user();
        if (! $user) {
            return response()->json(['message' => 'Non authentifié.'], 401);
        }

        $visit = Visit::with([
            'service:id,name',
            'careRequest:id,reference',
            'professional.professionalProfile.profession',
        ])
            ->where('patient_id', $user->id)
            ->where('status', Visit::STATUS_COMPLETED)
            ->whereDoesntHave('reviews', fn ($q) => $q->where('reviewer_role', VisitReview::ROLE_PATIENT))
            ->orderByDesc('completed_at')
            ->orderByDesc('updated_at')
            ->first();

        if (! $visit) {
            return response()->json(['pending_review' => null]);
        }

        $proProfile = $visit->professional?->professionalProfile;
        $proName = $proProfile
            ? trim("{$proProfile->first_name} {$proProfile->last_name}")
            : ($visit->professional?->name ?? 'Professionnel');

        return response()->json([
            'pending_review' => [
                'visit_id' => $visit->id,
                'care_request_id' => $visit->care_request_id,
                'reference' => $visit->careRequest?->reference
                    ?: 'REQ-'.str_pad((string) $visit->care_request_id, 5, '0', STR_PAD_LEFT),
                'service_name' => $visit->service?->name ?? 'Soin à domicile',
                'visit_date' => $visit->visit_date?->format('Y-m-d')
                    ?? $visit->scheduled_at?->format('Y-m-d'),
                'visit_time' => $visit->visit_time ?? $visit->scheduled_at?->format('H:i'),
                'price' => (float) $visit->price,
                'completed_at' => $visit->completed_at?->toIso8601String(),
                'professional' => [
                    'id' => $visit->professional_id,
                    'name' => $proName,
                    'profession' => $proProfile?->profession?->name,
                    'avatar_url' => $proProfile?->avatar_url,
                ],
            ],
        ]);
    }
}
