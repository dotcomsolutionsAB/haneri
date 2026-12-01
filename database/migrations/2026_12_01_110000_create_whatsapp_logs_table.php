<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_logs', function (Blueprint $table) {
            $table->id();
            $table->string('recipient_mobile', 20);
            $table->unsignedBigInteger('recipient_user_id')->nullable();
            $table->string('template', 120)->nullable();
            $table->string('purpose', 60)->nullable();
            $table->string('status', 20); // sent | failed | skipped
            $table->string('provider_message_id', 120)->nullable();
            $table->text('error_message')->nullable();
            $table->string('related_type', 60)->nullable();
            $table->string('related_id', 60)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['recipient_mobile', 'created_at']);
            $table->index(['status', 'created_at']);
            $table->index(['template', 'created_at']);
            $table->foreign('recipient_user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_logs');
    }
};
