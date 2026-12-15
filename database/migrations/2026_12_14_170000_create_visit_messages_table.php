<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visit_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('visit_id')
                ->constrained('visits')
                ->cascadeOnDelete();
            $table->foreignId('sender_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->string('sender_role', 20); // patient | professional
            $table->text('body');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['visit_id', 'created_at'], 'visit_messages_visit_created_idx');
            $table->index(['visit_id', 'sender_id', 'read_at'], 'visit_messages_unread_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visit_messages');
    }
};
