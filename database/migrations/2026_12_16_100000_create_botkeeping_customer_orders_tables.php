<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

class CreateBotkeepingCustomerOrdersTables extends Migration
{
    public function up()
    {
        Schema::create('botkeeping_order_daily_sequences', function (Blueprint $table) {
            $table->date('order_date')->primary();
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamps();
        });

        Schema::create('botkeeping_orders', function (Blueprint $table) {
            $table->increments('id');
            $table->string('firestore_order_id', 64)->unique();
            $table->date('order_date');
            $table->unsignedInteger('order_number');
            $table->string('customer_uid', 128);
            $table->string('customer_name', 255);
            $table->string('customer_email', 255)->nullable();
            $table->string('fulfillment', 20);
            $table->text('delivery_address')->nullable();
            $table->text('customer_note')->nullable();
            $table->decimal('total', 12, 2);
            $table->string('status', 32)->default('submitted');
            $table->dateTime('ordered_at');
            $table->timestamps();
            $table->unique(['order_date', 'order_number']);
            $table->index(['customer_uid', 'ordered_at']);
            $table->index('status');
        });

        Schema::create('botkeeping_order_items', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('botkeeping_order_id');
            $table->string('firestore_order_id', 64);
            $table->unsignedInteger('product_id');
            $table->string('product_name', 255);
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 12, 2);
            $table->decimal('line_total', 12, 2);
            $table->text('image_url')->nullable();
            $table->timestamps();
            $table->index('botkeeping_order_id');
            $table->index('firestore_order_id');
            $table->index('product_id');
        });
    }

    public function down()
    {
        Schema::drop('botkeeping_order_items');
        Schema::drop('botkeeping_orders');
        Schema::drop('botkeeping_order_daily_sequences');
    }
}
