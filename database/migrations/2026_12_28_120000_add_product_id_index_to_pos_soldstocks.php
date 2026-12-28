<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

class AddProductIdIndexToPosSoldstocks extends Migration
{
    public function up()
    {
        if (Schema::hasTable('p_o_s_soldstocks') && Schema::hasColumn('p_o_s_soldstocks', 'product_id')) {
            Schema::table('p_o_s_soldstocks', function (Blueprint $table) {
                $table->index('product_id', 'pos_soldstocks_product_id_index');
            });
        }
    }

    public function down()
    {
        if (Schema::hasTable('p_o_s_soldstocks') && Schema::hasColumn('p_o_s_soldstocks', 'product_id')) {
            Schema::table('p_o_s_soldstocks', function (Blueprint $table) {
                $table->dropIndex('pos_soldstocks_product_id_index');
            });
        }
    }
}
