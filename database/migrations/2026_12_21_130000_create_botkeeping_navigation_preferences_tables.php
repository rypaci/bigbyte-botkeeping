<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

class CreateBotkeepingNavigationPreferencesTables extends Migration
{
    public function up()
    {
        Schema::create('botkeeping_navigation_preferences', function (Blueprint $table) {
            $table->increments('id');
            $table->string('user_uid', 128);
            $table->string('role', 32);
            $table->text('pinned_items');
            $table->string('landing_page', 128);
            $table->timestamps();
            $table->unique(['user_uid', 'role'], 'botkeep_nav_user_role_unique');
        });

        Schema::create('botkeeping_navigation_role_states', function (Blueprint $table) {
            $table->increments('id');
            $table->string('user_uid', 128)->unique();
            $table->string('current_role', 32);
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('botkeeping_navigation_role_states');
        Schema::dropIfExists('botkeeping_navigation_preferences');
    }
}
