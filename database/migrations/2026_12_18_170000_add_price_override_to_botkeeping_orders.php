<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

class AddPriceOverrideToBotkeepingOrders extends Migration
{
    public function up()
    {
        Schema::table('botkeeping_orders', function (Blueprint $table) {
            $table->decimal('price_override', 12, 2)->nullable()->after('total');
        });
    }

    public function down()
    {
        Schema::table('botkeeping_orders', function (Blueprint $table) {
            $table->dropColumn('price_override');
        });
    }
}
