<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class SubscriptionPlan extends Model
{
    use HasFactory;

    public const DURATION_MONTH = 'month';

    public const DURATION_THREE_MONTHS = '3_months';

    public const DURATION_YEAR = 'year';

    protected $fillable = [
        'name',
        'description',
        'price_month',
        'price_3_months',
        'price_year',
        'features',
        'is_active',
        'sort_order',
        'profession_id',
    ];

    protected $appends = [
        'billing_options',
        'profession_ids',
    ];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'price_month' => 'float',
            'price_3_months' => 'float',
            'price_year' => 'float',
            'features' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'profession_id' => 'integer',
        ];
    }

    public function profession(): BelongsTo
    {
        return $this->belongsTo(Profession::class);
    }

    /**
     * Professions targeted by this subscription plan.
     *
     * @return BelongsToMany<Profession, $this>
     */
    public function professions(): BelongsToMany
    {
        return $this->belongsToMany(Profession::class, 'profession_subscription_plan')
            ->withTimestamps();
    }

    /**
     * List of associated profession IDs.
     *
     * @return list<int>
     */
    public function getProfessionIdsAttribute(): array
    {
        if ($this->relationLoaded('professions')) {
            return $this->professions
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
        }

        return $this->professions()
            ->pluck('professions.id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Structured payment duration options with automatic discount calculation.
     *
     * @return list<array<string, mixed>>
     */
    public function getBillingOptionsAttribute(): array
    {
        $monthly = (float) $this->price_month;
        $threeMonths = (float) $this->price_3_months;
        $yearly = (float) $this->price_year;

        $discount3m = ($monthly > 0 && $threeMonths < $monthly * 3)
            ? (int) round((1 - ($threeMonths / ($monthly * 3))) * 100)
            : 0;

        $discountYear = ($monthly > 0 && $yearly < $monthly * 12)
            ? (int) round((1 - ($yearly / ($monthly * 12))) * 100)
            : 0;

        return [
            [
                'duration' => self::DURATION_MONTH,
                'label' => '1 mois',
                'months' => 1,
                'price' => $monthly,
                'monthly_equivalent' => $monthly,
                'discount_percent' => 0,
            ],
            [
                'duration' => self::DURATION_THREE_MONTHS,
                'label' => '3 mois',
                'months' => 3,
                'price' => $threeMonths,
                'monthly_equivalent' => round($threeMonths / 3, 2),
                'discount_percent' => max(0, $discount3m),
            ],
            [
                'duration' => self::DURATION_YEAR,
                'label' => '1 an',
                'months' => 12,
                'price' => $yearly,
                'monthly_equivalent' => round($yearly / 12, 2),
                'discount_percent' => max(0, $discountYear),
            ],
        ];
    }
}
