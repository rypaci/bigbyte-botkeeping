<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

class AddBookingDateToBotkeepingOrders extends Migration
{
    public function up()
    {
        if (Schema::hasTable('botkeeping_orders') &&
            !Schema::hasColumn('botkeeping_orders', 'booking_date')) {
            Schema::table('botkeeping_orders', function (Blueprint $table) {
                $table->date('booking_date')->nullable()->after('order_date');
            });
        }
    }

    public function down()
    {
        if (Schema::hasTable('botkeeping_orders') &&
            Schema::hasColumn('botkeeping_orders', 'booking_date')) {
            Schema::table('botkeeping_orders', function (Blueprint $table) {
                $table->dropColumn('booking_date');
            });
        }
    }
}
