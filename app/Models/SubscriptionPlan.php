<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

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
    ];

    protected $appends = [
        'billing_options',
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
        ];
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
