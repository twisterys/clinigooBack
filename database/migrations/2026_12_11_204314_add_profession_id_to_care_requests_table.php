<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add profession_id to care requests and backfill it from each
     * request's service (via the profession_service pivot).
     *
     * Existing production rows only store service_id; every service is
     * linked to at least one profession, so the first linked profession
     * (earliest pivot row) is used. Rows whose service has no profession
     * keep a null profession_id.
     */
    public function up(): void
    {
        Schema::table('care_requests', function (Blueprint $table) {
            $table
                ->foreignId('profession_id')
                ->nullable()
                ->after('service_id')
                ->constrained('professions')
                ->nullOnDelete();
        });

        DB::statement(
            <<<'SQL'
                UPDATE care_requests
                SET profession_id = (
                    SELECT ps.profession_id
                    FROM profession_service ps
                    WHERE ps.service_id = care_requests.service_id
                    ORDER BY ps.created_at ASC, ps.profession_id ASC
                    LIMIT 1
                )
                WHERE profession_id IS NULL
                  AND service_id IS NOT NULL
                  AND EXISTS (
                      SELECT 1
                      FROM profession_service ps
                      WHERE ps.service_id = care_requests.service_id
                  )
            SQL
            ,
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('care_requests', function (Blueprint $table) {
            $table->dropForeign(['profession_id']);
            $table->dropColumn('profession_id');
        });
    }
};
