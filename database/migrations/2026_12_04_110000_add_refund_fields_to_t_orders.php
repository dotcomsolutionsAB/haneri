<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('t_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('t_orders', 'razorpay_refund_id')) {
                $table->string('razorpay_refund_id', 80)->nullable()->after('razorpay_order_id');
            }
            if (! Schema::hasColumn('t_orders', 'refund_amount')) {
                $table->decimal('refund_amount', 10, 2)->nullable()->after('razorpay_refund_id');
            }
            if (! Schema::hasColumn('t_orders', 'refunded_at')) {
                $table->timestamp('refunded_at')->nullable()->after('refund_amount');
            }
        });
    }

    public function down(): void
    {
        Schema::table('t_orders', function (Blueprint $table) {
            foreach (['refunded_at', 'refund_amount', 'razorpay_refund_id'] as $column) {
                if (Schema::hasColumn('t_orders', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
