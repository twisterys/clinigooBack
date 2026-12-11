<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProfessionalSubscription extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_PENDING = 'pending';

    protected $fillable = [
        'professional_profile_id',
        'subscription_plan_id',
        'duration',
        'price',
        'status',
        'starts_at',
        'expires_at',
        'cancelled_at',
        'notes',
        'managed_by',
    ];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'professional_profile_id' => 'integer',
            'subscription_plan_id' => 'integer',
            'price' => 'float',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'managed_by' => 'integer',
        ];
    }

    public function professionalProfile(): BelongsTo
    {
        return $this->belongsTo(ProfessionalProfile::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    public function managedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'managed_by');
    }

    public function isCurrentlyActive(): bool
    {
        if ($this->status !== self::STATUS_ACTIVE) {
            return false;
        }

        return $this->expires_at === null || $this->expires_at->isFuture();
    }

    public static function computeExpiresAt(CarbonInterface $startsAt, string $duration): CarbonInterface
    {
        return match ($duration) {
            SubscriptionPlan::DURATION_THREE_MONTHS => $startsAt->toImmutable()->addMonths(3),
            SubscriptionPlan::DURATION_YEAR => $startsAt->toImmutable()->addYear(),
            default => $startsAt->toImmutable()->addMonth(),
        };
    }

    public static function priceForDuration(SubscriptionPlan $plan, string $duration): float
    {
        return match ($duration) {
            SubscriptionPlan::DURATION_THREE_MONTHS => (float) $plan->price_3_months,
            SubscriptionPlan::DURATION_YEAR => (float) $plan->price_year,
            default => (float) $plan->price_month,
        };
    }
}
