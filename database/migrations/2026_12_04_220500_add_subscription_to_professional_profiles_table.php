<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('professional_profiles', function (Blueprint $table) {
            $table->foreignId('subscription_plan_id')
                ->nullable()
                ->after('profession_id')
                ->constrained('subscription_plans')
                ->nullOnDelete();
            $table->string('subscription_duration', 20)->nullable()->after('subscription_plan_id');
            $table->timestamp('subscription_started_at')->nullable()->after('subscription_duration');
            $table->timestamp('subscription_expires_at')->nullable()->after('subscription_started_at');
        });
    }

    public function down(): void
    {
        Schema::table('professional_profiles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('subscription_plan_id');
            $table->dropColumn([
                'subscription_duration',
                'subscription_started_at',
                'subscription_expires_at',
            ]);
        });
    }
};
