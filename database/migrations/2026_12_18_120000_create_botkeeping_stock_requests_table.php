<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

class CreateBotkeepingStockRequestsTable extends Migration
{
    public function up()
    {
        Schema::create('botkeeping_stock_requests', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('product_id');
            $table->string('product_name', 255);
            $table->unsignedInteger('quantity');
            $table->string('batch_code', 50)->nullable();
            $table->date('expiry_date')->nullable();
            $table->string('batch_note', 255)->nullable();
            $table->string('requested_by_uid', 128)->nullable();
            $table->string('requested_by_name', 255)->nullable();
            $table->string('status', 32)->default('pending');
            $table->unsignedInteger('reviewed_by')->nullable();
            $table->string('reviewed_by_name', 255)->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamps();

            $table->index('product_id');
            $table->index('status');
            $table->index('requested_by_uid');
        });
    }

    public function down()
    {
        Schema::drop('botkeeping_stock_requests');
    }
}
