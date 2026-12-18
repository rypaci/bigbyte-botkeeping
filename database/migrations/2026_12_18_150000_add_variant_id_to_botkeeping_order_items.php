<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

class AddVariantIdToBotkeepingOrderItems extends Migration
{
    public function up()
    {
        Schema::table('botkeeping_order_items', function (Blueprint $table) {
            $table->unsignedInteger('variant_id')->nullable()->after('product_id');
            $table->foreign('variant_id')->references('id')->on('product_variants')->onDelete('set null');
            $table->index('variant_id');
        });
    }

    public function down()
    {
        Schema::table('botkeeping_order_items', function (Blueprint $table) {
            $table->dropForeign(['variant_id']);
            $table->dropColumn('variant_id');
        });
    }
}
