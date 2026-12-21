<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

class AddBookingTimeToBotkeepingOrders extends Migration
{
    public function up()
    {
        if (Schema::hasTable('botkeeping_orders') &&
            !Schema::hasColumn('botkeeping_orders', 'booking_time')) {
            Schema::table('botkeeping_orders', function (Blueprint $table) {
                $table->time('booking_time')->nullable()->after('booking_date');
            });
        }
    }

    public function down()
    {
        if (Schema::hasTable('botkeeping_orders') &&
            Schema::hasColumn('botkeeping_orders', 'booking_time')) {
            Schema::table('botkeeping_orders', function (Blueprint $table) {
                $table->dropColumn('booking_time');
            });
        }
    }
}
