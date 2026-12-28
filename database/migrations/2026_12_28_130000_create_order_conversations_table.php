<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

class CreateOrderConversationsTable extends Migration
{
    public function up()
    {
        if (Schema::hasTable('botkeeping_orders') &&
            !Schema::hasColumn('botkeeping_orders', 'approved_by_uid')) {
            Schema::table('botkeeping_orders', function (Blueprint $table) {
                $table->string('approved_by_uid', 128)->nullable();
                $table->string('approved_by_name', 255)->nullable();
            });
        }

        if (!Schema::hasTable('botkeeping_order_messages')) {
            Schema::create('botkeeping_order_messages', function (Blueprint $table) {
                $table->increments('id');
                $table->string('order_id', 64);
                $table->string('sender_uid', 128);
                $table->string('recipient_uid', 128)->nullable();
                $table->string('sender_name', 255);
                $table->text('body');
                $table->timestamps();
                $table->index(['order_id', 'id'], 'order_messages_order_id_id_index');
                $table->index('sender_uid', 'order_messages_sender_uid_index');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('botkeeping_order_messages');
        if (Schema::hasTable('botkeeping_orders') &&
            Schema::hasColumn('botkeeping_orders', 'approved_by_uid')) {
            Schema::table('botkeeping_orders', function (Blueprint $table) {
                $table->dropColumn(['approved_by_uid', 'approved_by_name']);
            });
        }
    }
}
