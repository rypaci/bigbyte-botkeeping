<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateShopProductDisplayGroups extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('shop_product_display_groups')) {
            Schema::create('shop_product_display_groups', function (Blueprint $table) {
                $table->increments('id');
                $table->string('display_title', 255);
                $table->string('display_description', 255)->nullable();
                $table->decimal('display_price', 10, 2)->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('shop_product_display_group_items')) {
            Schema::create('shop_product_display_group_items', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('group_id');
                $table->unsignedInteger('product_id');
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
                $table->unique('product_id');
                $table->index('group_id');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('shop_product_display_group_items');
        Schema::dropIfExists('shop_product_display_groups');
    }
}
