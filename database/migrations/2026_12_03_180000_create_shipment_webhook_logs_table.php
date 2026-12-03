<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipment_webhook_logs', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 32)->index();
            $table->string('awb', 80)->nullable()->index();
            $table->string('reference_no', 80)->nullable()->index();
            $table->string('status', 120)->nullable();
            $table->string('status_type', 40)->nullable();
            $table->string('status_location', 160)->nullable();
            $table->string('status_datetime', 64)->nullable();
            $table->boolean('authorized')->default(true)->index();
            $table->unsignedInteger('matched')->default(0);
            $table->unsignedInteger('emailed')->default(0);
            $table->string('ip_address', 45)->nullable();
            $table->text('error_message')->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_webhook_logs');
    }
};
