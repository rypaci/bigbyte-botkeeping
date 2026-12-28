<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

class CreateCoursesSsoTicketsTable extends Migration
{
    public function up()
    {
        Schema::create('courses_sso_tickets', function (Blueprint $table) {
            $table->string('token_hash', 64)->primary();
            $table->string('firebase_uid', 128);
            $table->string('email', 255);
            $table->string('name', 255)->default('');
            $table->text('google_id_token');
            $table->boolean('email_verified')->default(false);
            $table->dateTime('expires_at');
            $table->timestamps();
            $table->index('expires_at');
        });
    }

    public function down()
    {
        Schema::dropIfExists('courses_sso_tickets');
    }
}
