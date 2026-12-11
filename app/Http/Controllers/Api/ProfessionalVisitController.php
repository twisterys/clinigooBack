<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

class ProfessionalVisitController extends Controller
{
    protected function authenticatedProfessional(): User
    {
        /** @var User|null $user */
        $user = Auth::guard('api')->user();
        if (! $user || ! $user->isProfessional()) {
            abort(403, 'Accès réservé aux professionnels de santé.');
        }

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatVisit(Visit $visit): array
    {
        $cr = $visit->careRequest;
        $dob = $visit->beneficiary?->date_of_birth ?? $visit->patient?->patientProfile?->birthday;
        $age = null;
        if ($dob) {
            try {
                $age = Carbon::parse($dob)->age;
            } catch (\Throwable) {
                $age = null;
            }
        }

        $gender = $visit->beneficiary?->gender ?? $visit->patient?->patientProfile?->sexe;

        return [
            'id' => $visit->id,
            'care_request_id' => $visit->care_request_id,
            'care_request_offer_id' => $visit->care_request_offer_id,
            'reference' => $cr?->reference ?: 'REQ-'.str_pad((string) $visit->care_request_id, 5, '0', STR_PAD_LEFT),
            'status' => $visit->status,
            'price' => (float) $visit->price,
            'visit_date' => $visit->visit_date?->format('Y-m-d') ?? $visit->scheduled_at?->format('Y-m-d'),
            'visit_time' => $visit->visit_time ?? $visit->scheduled_at?->format('H:i'),
            'scheduled_at' => $visit->scheduled_at?->toIso8601String(),
            'notes' => $visit->notes,
            'started_at' => $visit->started_at?->toIso8601String(),
            'completed_at' => $visit->completed_at?->toIso8601String(),
            'created_at' => $visit->created_at?->toIso8601String(),
            'service' => $visit->service ? [
                'id' => $visit->service->id,
                'name' => $visit->service->name,
                'duration_minutes' => $visit->service->duration_minutes,
            ] : null,
            'patient' => [
                'name' => $visit->beneficiary
                    ? trim("{$visit->beneficiary->first_name} {$visit->beneficiary->last_name}")
                    : ($visit->patient?->name ?? 'Patient'),
                'phone' => $visit->beneficiary?->phone ?? $visit->patient?->patientProfile?->phone,
                'gender' => $gender,
                'age' => $age,
                'relationship' => $visit->beneficiary?->relationship,
                'medical_notes' => $visit->beneficiary?->medical_notes,
                'conditions' => $visit->beneficiary?->conditions,
            ],
            'address' => [
                'label' => $cr?->address_label ?? $visit->address?->label,
                'line' => $cr?->address_line ?? $visit->address?->address_line,
                'city' => $cr?->city ?? $visit->address?->city,
                'instructions' => $cr?->address_instructions ?? $visit->address?->instructions,
                'latitude' => ($lat = $cr?->latitude ?? $visit->address?->latitude) !== null ? (float) $lat : null,
                'longitude' => ($lng = $cr?->longitude ?? $visit->address?->longitude) !== null ? (float) $lng : null,
            ],
        ];
    }

    /**
     * List all visits belonging to the authenticated professional.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $this->authenticatedProfessional();
        $status = $request->query('status');

        $baseQuery = Visit::where('professional_id', $user->id);

        $counts = [
            'all' => (clone $baseQuery)->count(),
            'scheduled' => (clone $baseQuery)->where('status', Visit::STATUS_SCHEDULED)->count(),
            'in_progress' => (clone $baseQuery)->where('status', Visit::STATUS_IN_PROGRESS)->count(),
            'completed' => (clone $baseQuery)->where('status', Visit::STATUS_COMPLETED)->count(),
            'cancelled' => (clone $baseQuery)->where('status', Visit::STATUS_CANCELLED)->count(),
        ];

        $query = Visit::with([
            'service',
            'beneficiary',
            'address',
            'patient.patientProfile',
            'careRequest',
            'offer',
        ])
            ->where('professional_id', $user->id)
            ->orderByRaw('COALESCE(scheduled_at, created_at) ASC');

        if (! empty($status) && in_array($status, [
            Visit::STATUS_SCHEDULED,
            Visit::STATUS_IN_PROGRESS,
            Visit::STATUS_COMPLETED,
            Visit::STATUS_CANCELLED,
        ], true)) {
            $query->where('status', $status);
        }

        $visits = $query->get();

        return response()->json([
            'data' => $visits->map(fn (Visit $v) => $this->formatVisit($v))->values()->all(),
            'counts' => $counts,
        ]);
    }

    /**
     * Show a single visit belonging to the authenticated professional.
     */
    public function show(Visit $visit): JsonResponse
    {
        $user = $this->authenticatedProfessional();

        if ($visit->professional_id !== $user->id) {
            return response()->json([
                'message' => 'Accès refusé à cette visite.',
            ], 403);
        }

        $visit->load([
            'service',
            'beneficiary',
            'address',
            'patient.patientProfile',
            'careRequest',
            'offer',
        ]);

        return response()->json($this->formatVisit($visit));
    }

    /**
     * Update a visit status (in_progress, completed, cancelled).
     */
    public function updateStatus(Request $request, Visit $visit): JsonResponse
    {
        $user = $this->authenticatedProfessional();

        if ($visit->professional_id !== $user->id) {
            return response()->json([
                'message' => 'Accès refusé à cette visite.',
            ], 403);
        }

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:in_progress,completed,cancelled'],
        ]);

        $newStatus = $validated['status'];
        $updates = ['status' => $newStatus];

        if ($newStatus === Visit::STATUS_IN_PROGRESS && $visit->started_at === null) {
            $updates['started_at'] = now();
        } elseif ($newStatus === Visit::STATUS_COMPLETED && $visit->completed_at === null) {
            $updates['completed_at'] = now();
        } elseif ($newStatus === Visit::STATUS_CANCELLED && $visit->cancelled_at === null) {
            $updates['cancelled_at'] = now();
        }

        $visit->forceFill($updates)->save();

        if ($visit->careRequest) {
            $crUpdates = ['status' => $newStatus];
            if ($newStatus === Visit::STATUS_CANCELLED) {
                $crUpdates['cancelled_at'] = now();
            }
            $visit->careRequest->forceFill($crUpdates)->save();
        }

        $visit->load([
            'service',
            'beneficiary',
            'address',
            'patient.patientProfile',
            'careRequest',
            'offer',
        ]);

        return response()->json([
            'message' => 'Statut de la visite mis à jour avec succès.',
            'visit' => $this->formatVisit($visit),
        ]);
    }
}
