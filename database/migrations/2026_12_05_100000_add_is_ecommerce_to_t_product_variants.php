<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('t_product_variants')) {
            return;
        }

        if (! Schema::hasColumn('t_product_variants', 'is_ecommerce')) {
            Schema::table('t_product_variants', function (Blueprint $table) {
                // true = buy online; false = enquiry-only for this colour/option
                $table->boolean('is_ecommerce')->default(true)->after('is_cod');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('t_product_variants') && Schema::hasColumn('t_product_variants', 'is_ecommerce')) {
            Schema::table('t_product_variants', function (Blueprint $table) {
                $table->dropColumn('is_ecommerce');
            });
        }
    }
};
