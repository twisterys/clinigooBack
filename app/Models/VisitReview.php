<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VisitReview extends Model
{
    use HasFactory;

    public const ROLE_PATIENT = 'patient';

    public const ROLE_PROFESSIONAL = 'professional';

    protected $fillable = [
        'visit_id',
        'reviewer_id',
        'reviewee_id',
        'reviewer_role',
        'rating',
        'comment',
    ];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'visit_id' => 'integer',
            'reviewer_id' => 'integer',
            'reviewee_id' => 'integer',
            'rating' => 'integer',
        ];
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function reviewee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewee_id');
    }
}
