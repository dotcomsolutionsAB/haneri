<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('t_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('t_orders', 'payment_mode')) {
                $table->string('payment_mode', 20)->nullable()->after('payment_status');
            }
            if (! Schema::hasColumn('t_orders', 'advance_amount')) {
                $table->decimal('advance_amount', 10, 2)->nullable()->after('payment_mode');
            }
            if (! Schema::hasColumn('t_orders', 'balance_amount')) {
                $table->decimal('balance_amount', 10, 2)->nullable()->after('advance_amount');
            }
            if (! Schema::hasColumn('t_orders', 'balance_collected_at')) {
                $table->timestamp('balance_collected_at')->nullable()->after('balance_amount');
            }
        });

        $this->allowEnumValues('t_orders', 'payment_status', ['partially_paid', 'refunded']);
        $this->allowEnumValues('t_payment_records', 'status', ['refunded']);
    }

    /**
     * The widened status lists are kept: shrinking them could destroy the status of real orders.
     */
    public function down(): void
    {
        Schema::table('t_orders', function (Blueprint $table) {
            foreach (['balance_collected_at', 'balance_amount', 'advance_amount', 'payment_mode'] as $column) {
                if (Schema::hasColumn('t_orders', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    /**
     * Add values to an ENUM while keeping every value the live column already has.
     * Does nothing when the column is not an ENUM.
     *
     * @param  array<int, string>  $values
     */
    private function allowEnumValues(string $table, string $column, array $values): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $row = DB::selectOne(
            'SELECT COLUMN_TYPE AS column_type FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [DB::getTablePrefix() . $table, $column]
        );
        $type = (string) ($row->column_type ?? '');
        if (stripos($type, 'enum(') !== 0) {
            return;
        }

        preg_match_all("/'((?:[^']|'')*)'/", $type, $matches);
        $current = array_map(static fn ($v) => str_replace("''", "'", $v), $matches[1]);
        $missing = array_values(array_diff($values, $current));
        if ($missing === []) {
            return;
        }

        $list = implode(', ', array_map(
            static fn ($v) => "'" . str_replace("'", "''", $v) . "'",
            array_merge($current, $missing)
        ));
        $prefixed = DB::getTablePrefix() . $table;
        DB::statement("ALTER TABLE `{$prefixed}` MODIFY COLUMN `{$column}` ENUM({$list}) NOT NULL DEFAULT 'pending'");
    }
};
