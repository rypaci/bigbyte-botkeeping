<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

class AddOrderWorkflowFieldsToBotkeepingOrders extends Migration
{
    public function up()
    {
        Schema::table('botkeeping_orders', function (Blueprint $table) {
            $table->string('operator_name', 255)->nullable();
            $table->text('operator_note')->nullable();
            $table->text('item_photo_url')->nullable();
            $table->text('payment_proof_url')->nullable();
            $table->dateTime('payment_submitted_at')->nullable();
            $table->dateTime('payment_received_at')->nullable();
            $table->dateTime('out_for_delivery_at')->nullable();
            $table->dateTime('delivered_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancelled_by', 128)->nullable();
            $table->text('cancellation_note')->nullable();
        });
    }

    public function down()
    {
        Schema::table('botkeeping_orders', function (Blueprint $table) {
            $table->dropColumn([
                'operator_name', 'operator_note', 'item_photo_url', 'payment_proof_url',
                'payment_submitted_at', 'payment_received_at', 'out_for_delivery_at',
                'delivered_at', 'cancelled_at', 'cancelled_by', 'cancellation_note',
            ]);
        });
    }
}
