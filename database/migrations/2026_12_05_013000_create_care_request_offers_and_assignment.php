<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('care_requests', function (Blueprint $table) {
            $table->foreignId('assigned_professional_id')
                ->nullable()
                ->after('address_id')
                ->constrained('users')
                ->nullOnDelete();
            $table->decimal('agreed_price', 10, 2)->nullable()->after('status');
            $table->timestamp('assigned_at')->nullable()->after('agreed_price');
        });

        Schema::create('care_request_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('care_request_id')->constrained('care_requests')->cascadeOnDelete();
            $table->foreignId('professional_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('proposed_price', 10, 2);
            $table->date('proposed_date')->nullable();
            $table->string('proposed_time', 20)->nullable();
            $table->text('message')->nullable();
            $table->string('status', 20)->default('pending'); // pending, accepted, refused, cancelled
            $table->text('refusal_reason')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->index(['care_request_id', 'status']);
            $table->index(['professional_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('care_request_offers');

        Schema::table('care_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assigned_professional_id');
            $table->dropColumn(['agreed_price', 'assigned_at']);
        });
    }
};
