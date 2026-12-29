<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Set when a user marks a batch as sold in the expiry warning list: when it was
 * marked, and the remark ("Sold"). The batch's stock is unchanged.
 */
class AddNoticeDismissedAtToProductBatches extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('product_batches')) {
            return;
        }

        if (!Schema::hasColumn('product_batches', 'notice_dismissed_at')) {
            Schema::table('product_batches', function (Blueprint $table) {
                $table->dateTime('notice_dismissed_at')->nullable();
            });
        }

        if (!Schema::hasColumn('product_batches', 'notice_remarks')) {
            Schema::table('product_batches', function (Blueprint $table) {
                $table->string('notice_remarks', 255)->nullable();
            });
        }
    }

    public function down()
    {
        if (!Schema::hasTable('product_batches')) {
            return;
        }

        foreach (['notice_remarks', 'notice_dismissed_at'] as $column) {
            if (Schema::hasColumn('product_batches', $column)) {
                Schema::table('product_batches', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
}
