<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Visit extends Model
{
    use HasFactory;

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'care_request_id',
        'care_request_offer_id',
        'professional_id',
        'patient_id',
        'beneficiary_id',
        'service_id',
        'address_id',
        'price',
        'visit_date',
        'visit_time',
        'scheduled_at',
        'status',
        'notes',
        'started_at',
        'completed_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'care_request_id' => 'integer',
            'care_request_offer_id' => 'integer',
            'professional_id' => 'integer',
            'patient_id' => 'integer',
            'beneficiary_id' => 'integer',
            'service_id' => 'integer',
            'address_id' => 'integer',
            'price' => 'float',
            'visit_date' => 'date:Y-m-d',
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function careRequest(): BelongsTo
    {
        return $this->belongsTo(CareRequest::class);
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(CareRequestOffer::class, 'care_request_offer_id');
    }

    public function professional(): BelongsTo
    {
        return $this->belongsTo(User::class, 'professional_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'patient_id');
    }

    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(Beneficiary::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function address(): BelongsTo
    {
        return $this->belongsTo(Address::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(VisitMessage::class)->orderBy('created_at');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(VisitReview::class);
    }

    /**
     * Visits move forward only: scheduled -> in progress -> completed, or scheduled -> cancelled.
     */
    public function canTransitionTo(string $status): bool
    {
        $allowed = match ($this->status) {
            self::STATUS_SCHEDULED => [self::STATUS_IN_PROGRESS, self::STATUS_CANCELLED],
            self::STATUS_IN_PROGRESS => [self::STATUS_COMPLETED],
            default => [],
        };

        return in_array($status, $allowed, true);
    }

    public function isClosed(): bool
    {
        return in_array($this->status, [
            self::STATUS_COMPLETED,
            self::STATUS_CANCELLED,
        ], true);
    }
}
