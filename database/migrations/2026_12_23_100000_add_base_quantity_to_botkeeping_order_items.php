<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddBaseQuantityToBotkeepingOrderItems extends Migration
{
    public function up()
    {
        if (!$this->tableExists('botkeeping_order_items')) {
            throw new \RuntimeException('The botkeeping_order_items table must exist before adding base quantities.');
        }

        if (!$this->columnExists('botkeeping_order_items', 'base_quantity')) {
            Schema::table('botkeeping_order_items', function (Blueprint $table) {
                $table->unsignedInteger('base_quantity')->nullable();
            });
        }

        DB::table('botkeeping_order_items')
            ->whereNull('base_quantity')
            ->update(['base_quantity' => DB::raw('quantity')]);
    }

    public function down()
    {
        if ($this->tableExists('botkeeping_order_items') &&
            $this->columnExists('botkeeping_order_items', 'base_quantity')) {
            Schema::table('botkeeping_order_items', function (Blueprint $table) {
                $table->dropColumn('base_quantity');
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
