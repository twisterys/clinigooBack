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

class ProfessionalDossierReviewedMail extends Mailable implements ShouldQueue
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

    public function __construct(
        User $user,
        ProfessionalProfile $profile,
        string $decision,
        ?string $rejectionReason = null,
    ) {
        $this->afterCommit();

        $this->recipientName = trim((string) ($profile->full_name ?: $user->name));
        $this->professionName = $profile->profession?->name ?? 'Professionnel de santé';
        $this->isApproved = $decision === 'validate';
        $this->rejectionReason = $rejectionReason;
        $this->portalUrl = rtrim((string) env('FRONTEND_URL', 'http://localhost:3000'), '/').'/login';
    }

    public function envelope(): Envelope
    {
        $subject = $this->isApproved
            ? 'Félicitations ! Votre candidature a été validée — Clinigoo'
            : 'Mise à jour de votre candidature — Clinigoo';

        return new Envelope(
            subject: $subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.professional-dossier-reviewed',
        );
    }
}
