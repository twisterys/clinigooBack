<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('professions', function (Blueprint $table) {
            if (! Schema::hasColumn('professions', 'normal_escalation_minutes')) {
                $table->unsignedSmallInteger('normal_escalation_minutes')
                    ->default(5)
                    ->after('is_active');
            }

            if (! Schema::hasColumn('professions', 'urgent_escalation_minutes')) {
                $table->unsignedSmallInteger('urgent_escalation_minutes')
                    ->default(2)
                    ->after('normal_escalation_minutes');
            }
        });

        DB::table('professions')
            ->whereNull('normal_escalation_minutes')
            ->update(['normal_escalation_minutes' => 5]);

        DB::table('professions')
            ->whereNull('urgent_escalation_minutes')
            ->update(['urgent_escalation_minutes' => 2]);
    }

    public function down(): void
    {
        Schema::table('professions', function (Blueprint $table) {
            $columns = array_filter(
                ['normal_escalation_minutes', 'urgent_escalation_minutes'],
                fn (string $column) => Schema::hasColumn('professions', $column)
            );

            if ($columns !== []) {
                $table->dropColumn(array_values($columns));
            }
        });
    }
};
