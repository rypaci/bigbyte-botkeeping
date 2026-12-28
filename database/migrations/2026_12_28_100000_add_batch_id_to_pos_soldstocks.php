<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Links a POS sale line to the product batch the cashier picked, so that batch's
 * remaining quantity goes down. Existing sale lines stay NULL and keep being
 * allocated to batches first-expiry-first-out.
 */
class AddBatchIdToPosSoldstocks extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('p_o_s_soldstocks')) {
            return;
        }

        if (!Schema::hasColumn('p_o_s_soldstocks', 'batch_id')) {
            Schema::table('p_o_s_soldstocks', function (Blueprint $table) {
                $table->unsignedInteger('batch_id')->nullable()->after('variant_id');
                $table->index('batch_id', 'pos_soldstocks_batch_id_index');
            });
        }
    }

    public function down()
    {
        if (!Schema::hasTable('p_o_s_soldstocks') ||
            !Schema::hasColumn('p_o_s_soldstocks', 'batch_id')) {
            return;
        }

        Schema::table('p_o_s_soldstocks', function (Blueprint $table) {
            $table->dropIndex('pos_soldstocks_batch_id_index');
            $table->dropColumn('batch_id');
        });
    }
}
