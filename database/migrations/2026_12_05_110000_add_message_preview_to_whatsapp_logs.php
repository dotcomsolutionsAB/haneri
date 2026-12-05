<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('whatsapp_logs')) {
            return;
        }

        if (! Schema::hasColumn('whatsapp_logs', 'message_preview')) {
            Schema::table('whatsapp_logs', function (Blueprint $table) {
                $table->text('message_preview')->nullable()->after('error_message');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('whatsapp_logs') && Schema::hasColumn('whatsapp_logs', 'message_preview')) {
            Schema::table('whatsapp_logs', function (Blueprint $table) {
                $table->dropColumn('message_preview');
            });
        }
    }
};
