<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!app()->environment('staging', 'testing')) return;
        Schema::create('mobile_service_stops', function (Blueprint $table) {
            // One current stop per person, including people with more than one app.
            $table->unsignedBigInteger('user_id')->primary();
            $table->uuid('session_id')->unique();
            $table->unsignedBigInteger('assignment_id')->unique();
            $table->unsignedInteger('revision');
            $table->unsignedInteger('position');
            $table->string('role', 12);
            $table->unsignedBigInteger('grant_id');
            $table->char('device_hash', 64);
            $table->timestamp('expires_at');
        });
    }

    public function down(): void
    {
        if (app()->environment('staging', 'testing')) Schema::dropIfExists('mobile_service_stops');
    }
};
