<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Client\CareRequestStoreRequest;
use App\Http\Requests\Api\Client\CareRequestUpdateRequest;
use App\Models\CareRequest;
use App\Models\CareRequestOffer;
use App\Services\CareRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CareRequestController extends Controller
{
    public function __construct(protected CareRequestService $careRequestService) {}

    public function index(Request $request): JsonResponse
    {
        $careRequests = $this->careRequestService->getForUser(auth()->id());

        return response()->json([
            'items' => $careRequests,
            'data' => $careRequests,
        ]);
    }

    public function store(CareRequestStoreRequest $request): JsonResponse
    {
        $careRequest = $this->careRequestService->store(
            auth()->id(),
            $request->validated(),
            $request->file('documents', [])
        );

        return response()->json($careRequest, 201);
    }

    public function show(Request $request, CareRequest $careRequest): JsonResponse
    {
        $careRequest->load([
            'documents',
            'service',
            'beneficiary',
            'address',
            'assignedProfessional.professionalProfile.profession',
            'offers.professional.professionalProfile.profession',
        ]);

        return response()->json($careRequest);
    }

    public function update(CareRequestUpdateRequest $request, CareRequest $careRequest): JsonResponse
    {
        $careRequest = $this->careRequestService->update($careRequest, $request->validated());

        return response()->json($careRequest);
    }

    /**
     * Patient accepts a professional's counter-offer -> assigns the care request.
     */
    public function acceptOffer(Request $request, CareRequest $careRequest, CareRequestOffer $offer): JsonResponse
    {
        if ($careRequest->user_id !== auth()->id() || $offer->care_request_id !== $careRequest->id) {
            return response()->json(['message' => 'Offre introuvable ou accès refusé.'], 403);
        }

        $updated = DB::transaction(function () use ($careRequest, $offer) {
            /** @var CareRequest $locked */
            $locked = CareRequest::where('id', $careRequest->id)->lockForUpdate()->firstOrFail();
            /** @var CareRequestOffer $lockedOffer */
            $lockedOffer = CareRequestOffer::where('id', $offer->id)->lockForUpdate()->firstOrFail();

            if ($locked->assigned_professional_id !== null || $lockedOffer->status !== CareRequestOffer::STATUS_PENDING) {
                return null;
            }

            $lockedOffer->forceFill([
                'status' => CareRequestOffer::STATUS_ACCEPTED,
                'responded_at' => now(),
            ])->save();

            // Cancel all other pending offers
            $locked->offers()
                ->where('id', '!=', $lockedOffer->id)
                ->where('status', CareRequestOffer::STATUS_PENDING)
                ->update([
                    'status' => CareRequestOffer::STATUS_CANCELLED,
                    'responded_at' => now(),
                ]);

            $finalDate = $lockedOffer->proposed_date?->format('Y-m-d') ?? $locked->date?->format('Y-m-d');
            $finalTime = $lockedOffer->proposed_time ?? $locked->time;
            $scheduledAt = $locked->scheduled_at;
            if ($finalDate && $finalTime) {
                try {
                    $scheduledAt = Carbon::parse("{$finalDate} {$finalTime}");
                } catch (\Throwable) {
                    // Keep existing scheduled_at if time format is non-standard
                }
            }

            $locked->forceFill([
                'assigned_professional_id' => $lockedOffer->professional_id,
                'assigned_at' => now(),
                'agreed_price' => $lockedOffer->proposed_price,
                'date' => $finalDate,
                'time' => $finalTime,
                'scheduled_at' => $scheduledAt,
                'status' => 'scheduled',
            ])->save();

            return $locked->fresh([
                'documents',
                'service',
                'beneficiary',
                'address',
                'assignedProfessional.professionalProfile.profession',
                'offers.professional.professionalProfile.profession',
            ]);
        });

        if (! $updated) {
            return response()->json([
                'message' => 'Cette offre ne peut plus être acceptée.',
            ], 409);
        }

        return response()->json([
            'message' => 'Offre acceptée ! Le professionnel est assigné à votre demande.',
            'care_request' => $updated,
        ]);
    }

    /**
     * Patient refuses a professional's counter-offer -> care request stays open for re-offer or direct accept.
     */
    public function refuseOffer(Request $request, CareRequest $careRequest, CareRequestOffer $offer): JsonResponse
    {
        if ($careRequest->user_id !== auth()->id() || $offer->care_request_id !== $careRequest->id) {
            return response()->json(['message' => 'Offre introuvable ou accès refusé.'], 403);
        }

        if ($offer->status !== CareRequestOffer::STATUS_PENDING) {
            return response()->json([
                'message' => 'Cette offre a déjà reçu une réponse.',
            ], 409);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $offer->forceFill([
            'status' => CareRequestOffer::STATUS_REFUSED,
            'refusal_reason' => isset($validated['reason']) ? trim((string) $validated['reason']) : null,
            'responded_at' => now(),
        ])->save();

        $careRequest->load([
            'documents',
            'service',
            'beneficiary',
            'address',
            'assignedProfessional.professionalProfile.profession',
            'offers.professional.professionalProfile.profession',
        ]);

        return response()->json([
            'message' => 'Offre refusée. Le professionnel peut vous faire une nouvelle proposition ou accepter votre demande initiale.',
            'care_request' => $careRequest,
        ]);
    }
}
