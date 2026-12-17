<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

class AddDeliveryQuoteAndPaymentToBotkeepingOrders extends Migration
{
    public function up()
    {
        Schema::table('botkeeping_orders', function (Blueprint $table) {
            $table->decimal('delivery_fee_amount', 12, 2)->nullable();
            $table->text('delivery_quote_url')->nullable();
            $table->text('delivery_payment_proof_url')->nullable();
            $table->dateTime('delivery_payment_submitted_at')->nullable();
            $table->dateTime('delivery_payment_received_at')->nullable();
        });
    }

    public function down()
    {
        Schema::table('botkeeping_orders', function (Blueprint $table) {
            $table->dropColumn([
                'delivery_fee_amount',
                'delivery_quote_url',
                'delivery_payment_proof_url',
                'delivery_payment_submitted_at',
                'delivery_payment_received_at',
            ]);
        });
    }
}
