<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

class AddVariantIdToPosSoldstocks extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('p_o_s_soldstocks')) {
            return;
        }

        if (!Schema::hasColumn('p_o_s_soldstocks', 'variant_id')) {
            Schema::table('p_o_s_soldstocks', function (Blueprint $table) {
                $table->unsignedInteger('variant_id')->nullable()->after('product_id');
                $table->index('variant_id', 'pos_soldstocks_variant_id_index');
            });
        }
    }

    public function down()
    {
        if (!Schema::hasTable('p_o_s_soldstocks') ||
            !Schema::hasColumn('p_o_s_soldstocks', 'variant_id')) {
            return;
        }

        Schema::table('p_o_s_soldstocks', function (Blueprint $table) {
            $table->dropIndex('pos_soldstocks_variant_id_index');
            $table->dropColumn('variant_id');
        });
    }
}
