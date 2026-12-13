<?php

namespace App\Mail;

use App\Models\ProfessionalProfile;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ProfessionalProfileChangesReviewedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * Number of attempts before marking the job as failed.
     */
    public int $tries = 3;

    /**
     * Backoff intervals (seconds) between retries.
     *
     * @var list<int>
     */
    public array $backoff = [10, 60, 180];

    public string $recipientName;

    public string $professionName;

    public bool $isApproved;

    public ?string $rejectionReason;

    public string $portalUrl;

    /** @var list<string> */
    public array $changedFields;

    /**
     * @param  array<string, mixed>  $pendingChanges
     */
    public function __construct(
        User $user,
        ProfessionalProfile $profile,
        string $decision,
        array $pendingChanges = [],
        ?string $rejectionReason = null,
    ) {
        $this->afterCommit();

        $this->recipientName = trim((string) ($profile->full_name ?: $user->name));
        $this->professionName = $profile->profession?->name ?? 'Professionnel de santé';
        $this->isApproved = $decision === 'approve';
        $this->rejectionReason = $rejectionReason;
        $this->portalUrl = rtrim((string) env('FRONTEND_URL', 'http://localhost:3000'), '/').'/login';
        $this->changedFields = self::labelsFor($pendingChanges);
    }

    /**
     * Human-readable labels for the submitted profile changes.
     *
     * @param  array<string, mixed>  $pendingChanges
     * @return list<string>
     */
    public static function labelsFor(array $pendingChanges): array
    {
        $labels = [
            'first_name' => 'Prénom',
            'last_name' => 'Nom',
            'sexe' => 'Genre',
            'id_number' => 'Numéro de CIN',
            'profession_id' => 'Profession',
            'services' => 'Prestations',
            'bio' => 'Biographie',
            'avatar' => 'Photo de profil',
        ];

        $result = [];
        foreach ($labels as $key => $label) {
            if (array_key_exists($key, $pendingChanges)) {
                $result[] = $label;
            }
        }

        return $result;
    }

    public function envelope(): Envelope
    {
        $subject = $this->isApproved
            ? 'Vos modifications de profil ont été approuvées — Clinigoo'
            : 'Vos modifications de profil ont été refusées — Clinigoo';

        return new Envelope(
            subject: $subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.professional-profile-changes-reviewed',
        );
    }
}
