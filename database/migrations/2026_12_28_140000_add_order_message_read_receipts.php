<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

class AddOrderMessageReadReceipts extends Migration
{
    public function up()
    {
        if (Schema::hasTable('botkeeping_order_messages')) {
            if (!Schema::hasColumn('botkeeping_order_messages', 'read_at')) {
                Schema::table('botkeeping_order_messages', function (Blueprint $table) {
                    $table->timestamp('read_at')->nullable();
                });
            }
            Schema::table('botkeeping_order_messages', function (Blueprint $table) {
                $table->index('recipient_uid', 'order_messages_recipient_uid_index');
            });
        }
    }

    public function down()
    {
        if (Schema::hasTable('botkeeping_order_messages')) {
            Schema::table('botkeeping_order_messages', function (Blueprint $table) {
                $table->dropIndex('order_messages_recipient_uid_index');
            });
            if (Schema::hasColumn('botkeeping_order_messages', 'read_at')) {
                Schema::table('botkeeping_order_messages', function (Blueprint $table) {
                    $table->dropColumn('read_at');
                });
            }
        }
    }
}
