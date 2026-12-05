<?php

namespace App\Mail;

use App\Models\ProfessionalDocument;
use App\Models\ProfessionalProfile;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ProfessionalDocumentReviewedMail extends Mailable implements ShouldQueue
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

    public string $documentName;

    public string $originalFileName;

    public bool $isApproved;

    public ?string $rejectionReason;

    public bool $reuploadAllowed;

    public string $portalUrl;

    public function __construct(
        User $user,
        ProfessionalProfile $profile,
        ProfessionalDocument $document,
        string $decision,
        ?string $rejectionReason = null,
        bool $reuploadAllowed = false,
    ) {
        $this->afterCommit();

        $this->recipientName = trim((string) ($profile->full_name ?: $user->name));
        $this->documentName = $document->professionDocument?->name ?? 'Document';
        $this->originalFileName = $document->original_name ?? '';
        $this->isApproved = $decision === 'validate';
        $this->rejectionReason = $rejectionReason;
        $this->reuploadAllowed = $reuploadAllowed;
        $this->portalUrl = rtrim((string) env('FRONTEND_URL', 'http://localhost:3000'), '/').'/login';
    }

    public function envelope(): Envelope
    {
        $subject = $this->isApproved
            ? "Document validé : {$this->documentName} — Clinigoo"
            : "Document refusé : {$this->documentName} — Clinigoo";

        return new Envelope(
            subject: $subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.professional-document-reviewed',
        );
    }
}
