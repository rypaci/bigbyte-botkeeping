<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

class AddCustomerPhoneToBotkeepingOrders extends Migration
{
    public function up()
    {
        Schema::table('botkeeping_orders', function (Blueprint $table) {
            $table->string('customer_phone', 32)->nullable()->after('customer_email');
        });
    }

    public function down()
    {
        Schema::table('botkeeping_orders', function (Blueprint $table) {
            $table->dropColumn('customer_phone');
        });
    }
}
