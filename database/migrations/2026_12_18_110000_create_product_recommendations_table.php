<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

class CreateProductRecommendationsTable extends Migration
{
    public function up()
    {
        Schema::create('product_recommendations', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('product_id');
            $table->unsignedInteger('recommended_product_id');
            $table->timestamps();
            $table->unique(
                ['product_id', 'recommended_product_id'],
                'product_recommendations_product_pair_unique'
            );
            $table->foreign('product_id', 'product_recommendations_product_fk')
                ->references('id')->on('products')->onDelete('cascade');
            $table->foreign('recommended_product_id', 'product_recommendations_recommended_fk')
                ->references('id')->on('products')->onDelete('cascade');
        });
    }

    public function down()
    {
        Schema::dropIfExists('product_recommendations');
    }
}
