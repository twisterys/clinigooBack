<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profession_subscription_plan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_plan_id')
                ->constrained('subscription_plans')
                ->cascadeOnDelete();
            $table->foreignId('profession_id')
                ->constrained('professions')
                ->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['subscription_plan_id', 'profession_id'], 'prof_sub_plan_unique');
        });

        // Backfill any existing valid profession_id values into the pivot table
        if (Schema::hasColumn('subscription_plans', 'profession_id')) {
            $existing = DB::table('subscription_plans')
                ->whereNotNull('profession_id')
                ->get(['id', 'profession_id']);

            $validProfessionIds = DB::table('professions')->pluck('id')->all();
            $now = now();

            foreach ($existing as $row) {
                if (in_array((int) $row->profession_id, $validProfessionIds, true)) {
                    DB::table('profession_subscription_plan')->insertOrIgnore([
                        'subscription_plan_id' => $row->id,
                        'profession_id' => $row->profession_id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('profession_subscription_plan');
    }
};
