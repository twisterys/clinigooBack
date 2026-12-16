<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitMessage;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class VisitChatController extends Controller
{
    /**
     * Resolve the authenticated participant (patient or professional) for this visit.
     *
     * @return array{0: User, 1: string}
     */
    protected function authorizeParticipant(Visit $visit): array
    {
        /** @var User|null $user */
        $user = Auth::guard('api')->user();
        if (! $user) {
            abort(401, 'Non authentifié.');
        }

        if ($user->id === $visit->professional_id) {
            return [$user, VisitMessage::ROLE_PROFESSIONAL];
        }

        if ($user->id === $visit->patient_id) {
            return [$user, VisitMessage::ROLE_PATIENT];
        }

        abort(403, 'Accès refusé à cette discussion.');
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatMessage(VisitMessage $msg, int $viewerId): array
    {
        $senderName = $msg->sender?->name ?? ($msg->sender_role === VisitMessage::ROLE_PROFESSIONAL ? 'Professionnel' : 'Patient');

        return [
            'id' => $msg->id,
            'visit_id' => $msg->visit_id,
            'sender_id' => $msg->sender_id,
            'sender_role' => $msg->sender_role,
            'sender_name' => $senderName,
            'is_mine' => $msg->sender_id === $viewerId,
            'body' => $msg->body,
            'read_at' => $msg->read_at?->toIso8601String(),
            'created_at' => $msg->created_at?->toIso8601String(),
        ];
    }

    /**
     * List chat messages for a visit and mark incoming messages as read.
     */
    public function index(Request $request, Visit $visit): JsonResponse
    {
        [$user, $viewerRole] = $this->authorizeParticipant($visit);

        $visit->loadMissing([
            'service:id,name',
            'careRequest:id,reference',
            'professional.professionalProfile:id,user_id,first_name,last_name',
            'patient.patientProfile:id,user_id,first_name,last_name',
            'beneficiary:id,first_name,last_name',
        ]);

        // Mark all incoming messages from the other party as read
        VisitMessage::where('visit_id', $visit->id)
            ->where('sender_id', '!=', $user->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        // Opening the chat also clears the matching in-app notifications
        AppNotification::where('user_id', $user->id)
            ->whereNull('read_at')
            ->where('type', AppNotification::TYPE_MESSAGE)
            ->where('data->visit_id', (string) $visit->id)
            ->update(['read_at' => now()]);

        $afterId = $request->query('after_id');
        $query = VisitMessage::with('sender:id,name')
            ->where('visit_id', $visit->id)
            ->orderBy('id');

        if ($afterId !== null && is_numeric($afterId)) {
            $query->where('id', '>', (int) $afterId);
        }

        $messages = $query->get();

        if ($viewerRole === VisitMessage::ROLE_PROFESSIONAL) {
            $peerName = $visit->beneficiary
                ? trim("{$visit->beneficiary->first_name} {$visit->beneficiary->last_name}")
                : ($visit->patient?->name ?? 'Patient');
            $peer = [
                'id' => $visit->patient_id,
                'name' => $peerName,
                'role' => VisitMessage::ROLE_PATIENT,
            ];
        } else {
            $proProfile = $visit->professional?->professionalProfile;
            $peerName = $proProfile
                ? trim("{$proProfile->first_name} {$proProfile->last_name}")
                : ($visit->professional?->name ?? 'Professionnel');
            $peer = [
                'id' => $visit->professional_id,
                'name' => $peerName,
                'role' => VisitMessage::ROLE_PROFESSIONAL,
            ];
        }

        $isClosed = $visit->isClosed();

        return response()->json([
            'visit_id' => $visit->id,
            'care_request_id' => $visit->care_request_id,
            'reference' => $visit->careRequest?->reference ?: 'REQ-'.str_pad((string) $visit->care_request_id, 5, '0', STR_PAD_LEFT),
            'service_name' => $visit->service?->name ?? 'Soin à domicile',
            'visit_status' => $visit->status,
            'is_closed' => $isClosed,
            'can_send' => ! $isClosed,
            'peer' => $peer,
            'messages' => $messages
                ->map(fn (VisitMessage $m) => $this->formatMessage($m, $user->id))
                ->values()
                ->all(),
        ]);
    }

    /**
     * Send a message in a visit chat (blocked if the visit is completed or cancelled).
     */
    public function store(Request $request, Visit $visit): JsonResponse
    {
        [$user, $senderRole] = $this->authorizeParticipant($visit);

        if ($visit->isClosed()) {
            return response()->json([
                'code' => 'VISIT_CLOSED',
                'message' => 'Cette visite est clôturée. Vous ne pouvez plus envoyer de messages.',
            ], 403);
        }

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ], [
            'body.required' => 'Veuillez saisir un message.',
            'body.max' => 'Le message ne peut pas dépasser 2000 caractères.',
        ]);

        $body = trim($validated['body']);
        if ($body === '') {
            return response()->json([
                'message' => 'Veuillez saisir un message.',
            ], 422);
        }

        $message = VisitMessage::create([
            'visit_id' => $visit->id,
            'sender_id' => $user->id,
            'sender_role' => $senderRole,
            'body' => $body,
        ]);

        $message->load('sender:id,name');

        try {
            $recipientId = $senderRole === VisitMessage::ROLE_PROFESSIONAL
                ? (int) $visit->patient_id
                : (int) $visit->professional_id;
            $senderName = $message->sender?->name
                ?? ($senderRole === VisitMessage::ROLE_PROFESSIONAL ? 'Votre professionnel' : 'Votre patient');
            $preview = mb_strlen($body) > 90 ? mb_substr($body, 0, 87).'…' : $body;

            if ($recipientId > 0) {
                app(NotificationService::class)->notify(
                    $recipientId,
                    AppNotification::TYPE_MESSAGE,
                    "Nouveau message de {$senderName}",
                    $preview,
                    [
                        'visit_id' => $visit->id,
                        'care_request_id' => $visit->care_request_id,
                        'sender_name' => $senderName,
                    ],
                );
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json([
            'message' => $this->formatMessage($message, $user->id),
        ], 201);
    }
}
