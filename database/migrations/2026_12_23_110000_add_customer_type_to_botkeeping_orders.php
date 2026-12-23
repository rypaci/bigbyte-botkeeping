<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddCustomerTypeToBotkeepingOrders extends Migration
{
    public function up()
    {
        if (!$this->tableExists('botkeeping_orders')) {
            throw new \RuntimeException('The botkeeping_orders table must exist before adding customer types.');
        }

        if (!$this->columnExists('botkeeping_orders', 'customer_type')) {
            Schema::table('botkeeping_orders', function (Blueprint $table) {
                $table->string('customer_type', 24)->nullable()->after('order_source');
            });
        }

        DB::table('botkeeping_orders')
            ->where('order_source', 'walk_in')
            ->whereNull('customer_type')
            ->update(['customer_type' => 'walk_in']);
    }

    public function down()
    {
        if ($this->tableExists('botkeeping_orders') &&
            $this->columnExists('botkeeping_orders', 'customer_type')) {
            Schema::table('botkeeping_orders', function (Blueprint $table) {
                $table->dropColumn('customer_type');
            });
        }
    }

    private function tableExists($table)
    {
        $statement = DB::connection()->getPdo()->prepare(
            'SELECT TABLE_NAME FROM information_schema.TABLES ' .
            'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $statement->execute([$table]);

        return count($statement->fetchAll(\PDO::FETCH_OBJ)) > 0;
    }

    private function columnExists($table, $column)
    {
        $statement = DB::connection()->getPdo()->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS ' .
            'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $statement->execute([$table, $column]);

        return count($statement->fetchAll(\PDO::FETCH_OBJ)) > 0;
    }
}
