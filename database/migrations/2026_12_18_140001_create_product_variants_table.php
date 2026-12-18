<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

class CreateProductVariantsTable extends Migration
{
    public function up()
    {
        Schema::create('product_variants', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('product_id');
            $table->string('variant_name');
            $table->decimal('price_override', 10, 2)->nullable();
            $table->unsignedInteger('stock_qty')->default(0);
            $table->timestamps();

            // The legacy products table is not consistently FK-openable on
            // deployment. Product ownership is enforced by the API instead.
            $table->unique(['product_id', 'variant_name']);
            $table->index('product_id');
        });
    }

    public function down()
    {
        Schema::drop('product_variants');
    }
}
