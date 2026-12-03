<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('t_carts') && ! Schema::hasColumn('t_carts', 'source')) {
            Schema::table('t_carts', function (Blueprint $table) {
                $table->string('source', 80)->nullable()->index()->after('quantity');
                $table->json('attribution')->nullable()->after('source');
            });
        }

        if (Schema::hasTable('t_orders') && ! Schema::hasColumn('t_orders', 'source')) {
            Schema::table('t_orders', function (Blueprint $table) {
                $table->string('source', 80)->nullable()->index()->after('shipping_address');
                $table->json('attribution')->nullable()->after('source');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('t_carts') && Schema::hasColumn('t_carts', 'source')) {
            Schema::table('t_carts', function (Blueprint $table) {
                $table->dropColumn(['source', 'attribution']);
            });
        }

        if (Schema::hasTable('t_orders') && Schema::hasColumn('t_orders', 'source')) {
            Schema::table('t_orders', function (Blueprint $table) {
                $table->dropColumn(['source', 'attribution']);
            });
        }
    }
};
