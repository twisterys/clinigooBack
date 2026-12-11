<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('professional_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('professional_profile_id')
                ->constrained('professional_profiles')
                ->cascadeOnDelete();
            $table->foreignId('subscription_plan_id')
                ->constrained('subscription_plans')
                ->cascadeOnDelete();
            $table->string('duration', 20)->default('month'); // month | 3_months | year
            $table->decimal('price', 10, 2)->default(0);
            $table->string('status', 20)->default('active'); // active | expired | suspended | cancelled | pending
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('managed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();

            $table->index(['professional_profile_id', 'status'], 'pro_subs_profile_status_idx');
            $table->index(['status', 'expires_at'], 'pro_subs_status_expires_idx');
        });

        // Backfill any existing subscriptions stored on professional_profiles
        if (Schema::hasColumn('professional_profiles', 'subscription_plan_id')) {
            $profiles = DB::table('professional_profiles')
                ->whereNotNull('subscription_plan_id')
                ->get([
                    'id',
                    'subscription_plan_id',
                    'subscription_duration',
                    'subscription_started_at',
                    'subscription_expires_at',
                ]);

            $plans = DB::table('subscription_plans')->get()->keyBy('id');
            $now = now();

            foreach ($profiles as $profile) {
                $plan = $plans->get($profile->subscription_plan_id);
                if (! $plan) {
                    continue;
                }

                $duration = $profile->subscription_duration ?: 'month';
                $price = match ($duration) {
                    '3_months' => (float) ($plan->price_3_months ?? 0),
                    'year' => (float) ($plan->price_year ?? 0),
                    default => (float) ($plan->price_month ?? 0),
                };

                $expiresAt = $profile->subscription_expires_at;
                $isExpired = $expiresAt !== null && \Illuminate\Support\Carbon::parse($expiresAt)->isPast();

                DB::table('professional_subscriptions')->insert([
                    'professional_profile_id' => $profile->id,
                    'subscription_plan_id' => $profile->subscription_plan_id,
                    'duration' => $duration,
                    'price' => $price,
                    'status' => $isExpired ? 'expired' : 'active',
                    'starts_at' => $profile->subscription_started_at ?? $now,
                    'expires_at' => $expiresAt,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('professional_subscriptions');
    }
};
