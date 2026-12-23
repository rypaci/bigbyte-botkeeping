<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

class CreateInventoryOrderReservationsTable extends Migration
{
    public function up()
    {
        Schema::create('inventory_order_reservations', function (Blueprint $table) {
            $table->increments('id');
            $table->string('order_id', 64);
            $table->unsignedInteger('order_item_id');
            $table->unsignedInteger('product_id');
            $table->unsignedInteger('variant_id')->nullable();
            $table->unsignedInteger('quantity');
            $table->timestamps();
            $table->unique('order_item_id');
            $table->index('order_id');
            $table->index('product_id');
            $table->index('variant_id');
        });
    }

    public function down()
    {
        Schema::drop('inventory_order_reservations');
    }
}
