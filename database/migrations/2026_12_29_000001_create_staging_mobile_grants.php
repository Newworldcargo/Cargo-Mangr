<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateStagingMobileGrants extends Migration
{
    public function up()
    {
        if (!app()->environment('staging', 'testing')) {
            return;
        }
        Schema::create('staging_mobile_grants', function (Blueprint $table) {
            $table->string('device_hash', 64)->primary();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('role', 16);
            $table->string('password_binding', 64);
            $table->unsignedBigInteger('portal_session_id')->nullable()->unique();
            $table->timestamps();
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('portal_session_id')->references('id')->on('customer_portal_bff_sessions')->onDelete('cascade');
        });
    }

    public function down()
    {
        if (app()->environment('staging', 'testing')) {
            Schema::dropIfExists('staging_mobile_grants');
        }
    }
}
