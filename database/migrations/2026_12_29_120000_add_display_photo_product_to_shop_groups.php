<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddDisplayPhotoProductToShopGroups extends Migration
{
    public function up()
    {
        if (Schema::hasTable('shop_product_display_groups') &&
            !Schema::hasColumn('shop_product_display_groups', 'display_photo_product_id')) {
            Schema::table('shop_product_display_groups', function (Blueprint $table) {
                $table->unsignedInteger('display_photo_product_id')->nullable();
            });
        }
    }

    public function down()
    {
        if (Schema::hasTable('shop_product_display_groups') &&
            Schema::hasColumn('shop_product_display_groups', 'display_photo_product_id')) {
            Schema::table('shop_product_display_groups', function (Blueprint $table) {
                $table->dropColumn('display_photo_product_id');
            });
        }
    }
}
