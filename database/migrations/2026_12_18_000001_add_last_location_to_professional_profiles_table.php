<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('professional_profiles', function (Blueprint $table) {
            if (! Schema::hasColumn('professional_profiles', 'last_latitude')) {
                $table->decimal('last_latitude', 10, 7)->nullable();
            }
            if (! Schema::hasColumn('professional_profiles', 'last_longitude')) {
                $table->decimal('last_longitude', 10, 7)->nullable();
            }
            if (! Schema::hasColumn('professional_profiles', 'last_location_accuracy')) {
                $table->double('last_location_accuracy')->nullable();
            }
            if (! Schema::hasColumn('professional_profiles', 'last_location_at')) {
                $table->timestamp('last_location_at')->nullable();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('professional_profiles', function (Blueprint $table) {
            $columns = array_filter(
                ['last_latitude', 'last_longitude', 'last_location_accuracy', 'last_location_at'],
                fn (string $column) => Schema::hasColumn('professional_profiles', $column)
            );

            if ($columns !== []) {
                $table->dropColumn(array_values($columns));
            }
        });
    }
};
