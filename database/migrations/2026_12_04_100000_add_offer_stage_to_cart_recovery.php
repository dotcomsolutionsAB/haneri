<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('t_cart_reminders') && ! Schema::hasColumn('t_cart_reminders', 'third_sent_at')) {
            Schema::table('t_cart_reminders', function (Blueprint $table) {
                $table->timestamp('third_sent_at')->nullable()->after('second_sent_at');
            });
        }

        // The coupon the magic link should apply automatically when the customer returns.
        if (Schema::hasTable('t_cart_restore_links') && ! Schema::hasColumn('t_cart_restore_links', 'coupon_code')) {
            Schema::table('t_cart_restore_links', function (Blueprint $table) {
                $table->string('coupon_code', 60)->nullable()->after('items');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('t_cart_reminders') && Schema::hasColumn('t_cart_reminders', 'third_sent_at')) {
            Schema::table('t_cart_reminders', function (Blueprint $table) {
                $table->dropColumn('third_sent_at');
            });
        }

        if (Schema::hasTable('t_cart_restore_links') && Schema::hasColumn('t_cart_restore_links', 'coupon_code')) {
            Schema::table('t_cart_restore_links', function (Blueprint $table) {
                $table->dropColumn('coupon_code');
            });
        }
    }
};
