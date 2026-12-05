<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->decimal('price_month', 10, 2)->default(0)->after('description');
            $table->decimal('price_3_months', 10, 2)->default(0)->after('price_month');
            $table->decimal('price_year', 10, 2)->default(0)->after('price_3_months');
        });

        // Backfill any existing rows before dropping legacy single-duration columns
        if (Schema::hasColumn('subscription_plans', 'price')) {
            DB::table('subscription_plans')->orderBy('id')->each(function ($row) {
                $base = (float) ($row->price ?? 0);
                $duration = $row->duration ?? 'month';
                $monthly = match ($duration) {
                    '3_months' => round($base / 3, 2),
                    'year' => round($base / 12, 2),
                    default => $base,
                };

                DB::table('subscription_plans')
                    ->where('id', $row->id)
                    ->update([
                        'price_month' => $duration === 'month' ? $base : $monthly,
                        'price_3_months' => $duration === '3_months' ? $base : round($monthly * 3, 2),
                        'price_year' => $duration === 'year' ? $base : round($monthly * 12, 2),
                    ]);
            });
        }

        Schema::table('subscription_plans', function (Blueprint $table) {
            $columns = array_values(array_filter(
                ['duration', 'duration_months', 'price'],
                fn (string $col) => Schema::hasColumn('subscription_plans', $col)
            ));
            if (! empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }

    public function down(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->string('duration', 20)->default('month')->after('description');
            $table->unsignedTinyInteger('duration_months')->default(1)->after('duration');
            $table->decimal('price', 10, 2)->default(0)->after('duration_months');
            $table->dropColumn(['price_month', 'price_3_months', 'price_year']);
        });
    }
};
