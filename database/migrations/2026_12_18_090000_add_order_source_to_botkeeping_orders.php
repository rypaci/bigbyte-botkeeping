<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

class AddOrderSourceToBotkeepingOrders extends Migration
{
    public function up()
    {
        Schema::table('botkeeping_orders', function (Blueprint $table) {
            $table->string('order_source', 32)->default('online')->after('customer_uid');
        });
    }

    public function down()
    {
        Schema::table('botkeeping_orders', function (Blueprint $table) {
            $table->dropColumn('order_source');
        });
    }
}
