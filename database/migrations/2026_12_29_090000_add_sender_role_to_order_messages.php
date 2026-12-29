<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

class AddSenderRoleToOrderMessages extends Migration
{
    public function up()
    {
        if (Schema::hasTable('botkeeping_order_messages') &&
            !Schema::hasColumn('botkeeping_order_messages', 'sender_role')) {
            Schema::table('botkeeping_order_messages', function (Blueprint $table) {
                $table->string('sender_role', 32)->nullable();
            });
        }
    }

    public function down()
    {
        if (Schema::hasTable('botkeeping_order_messages') &&
            Schema::hasColumn('botkeeping_order_messages', 'sender_role')) {
            Schema::table('botkeeping_order_messages', function (Blueprint $table) {
                $table->dropColumn('sender_role');
            });
        }
    }
}
