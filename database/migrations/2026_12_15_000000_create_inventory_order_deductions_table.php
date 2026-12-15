<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

class CreateInventoryOrderDeductionsTable extends Migration
{
    public function up()
    {
        Schema::create('inventory_order_deductions', function (Blueprint $table) {
            $table->increments('id');
            $table->string('order_id', 64);
            $table->unsignedInteger('product_id');
            $table->unsignedInteger('quantity');
            $table->timestamps();
            $table->unique(['order_id', 'product_id']);
            $table->index('product_id');
        });
    }

    public function down()
    {
        Schema::drop('inventory_order_deductions');
    }
}
