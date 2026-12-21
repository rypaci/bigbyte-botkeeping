<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

class AddOverrideAuditToBotkeepingStockRequests extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('botkeeping_stock_requests')) {
            return;
        }

        Schema::table('botkeeping_stock_requests', function (Blueprint $table) {
            if (!Schema::hasColumn('botkeeping_stock_requests', 'overridden_by_name')) {
                $table->string('overridden_by_name', 255)->nullable();
            }
            if (!Schema::hasColumn('botkeeping_stock_requests', 'overridden_at')) {
                $table->dateTime('overridden_at')->nullable();
            }
            if (!Schema::hasColumn('botkeeping_stock_requests', 'override_changes')) {
                $table->text('override_changes')->nullable();
            }
        });
    }

    public function down()
    {
        if (!Schema::hasTable('botkeeping_stock_requests')) {
            return;
        }

        Schema::table('botkeeping_stock_requests', function (Blueprint $table) {
            foreach (['overridden_by_name', 'overridden_at', 'override_changes'] as $column) {
                if (Schema::hasColumn('botkeeping_stock_requests', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
}
