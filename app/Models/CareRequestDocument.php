<?php

namespace App\Models;

use App\Concerns\HasPrivateFile;
use Database\Factories\CareRequestDocumentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CareRequestDocument extends Model
{
    use HasFactory, HasPrivateFile;

    protected static function newFactory()
    {
        return CareRequestDocumentFactory::new();
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'care_request_id',
        'original_name',
        'file_path',
        'mime_type',
        'file_size',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var array<int, string>
     */
    protected $appends = [
        'url',
    ];

    protected function fileRouteName(): string
    {
        return 'api.documents.care-request';
    }

    /**
     * Patients only see their own attachments; professionals and admins see all.
     */
    public function isViewableBy(User $user): bool
    {
        return $user->isAdmin()
            || $user->isProfessional()
            || $this->careRequest()->value('user_id') === $user->id;
    }

    /**
     * Get the care request that owns the document.
     */
    public function careRequest(): BelongsTo
    {
        return $this->belongsTo(CareRequest::class);
    }
}
