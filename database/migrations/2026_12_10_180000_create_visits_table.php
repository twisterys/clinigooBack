<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('care_request_id')->constrained('care_requests')->cascadeOnDelete();
            $table->foreignId('care_request_offer_id')->nullable()->constrained('care_request_offers')->nullOnDelete();
            $table->foreignId('professional_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('beneficiary_id')->nullable()->constrained('beneficiaries')->nullOnDelete();
            $table->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete();
            $table->foreignId('address_id')->nullable()->constrained('addresses')->nullOnDelete();
            $table->decimal('price', 10, 2);
            $table->date('visit_date')->nullable();
            $table->string('visit_time', 20)->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->string('status', 30)->default('scheduled');
            $table->text('notes')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['professional_id', 'status']);
            $table->index(['care_request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visits');
    }
};
