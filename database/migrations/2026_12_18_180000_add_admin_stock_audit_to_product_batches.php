<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

class AddAdminStockAuditToProductBatches extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('product_batches')) {
            return;
        }

        Schema::table('product_batches', function (Blueprint $table) {
            if (!Schema::hasColumn('product_batches', 'variant_id')) {
                $table->unsignedInteger('variant_id')->nullable()->after('product_id');
                $table->index('variant_id');
            }
            if (!Schema::hasColumn('product_batches', 'added_by_name')) {
                $table->string('added_by_name', 255)->nullable();
            }
            if (!Schema::hasColumn('product_batches', 'added_by_role')) {
                $table->string('added_by_role', 32)->nullable();
            }
            if (!Schema::hasColumn('product_batches', 'added_by_uid')) {
                $table->string('added_by_uid', 128)->nullable();
            }
        });
    }

    public function down()
    {
        if (!Schema::hasTable('product_batches')) {
            return;
        }

        Schema::table('product_batches', function (Blueprint $table) {
            foreach (['variant_id', 'added_by_name', 'added_by_role', 'added_by_uid'] as $column) {
                if (Schema::hasColumn('product_batches', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
}
