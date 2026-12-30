<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mobile_access_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('app', 12);
            $table->boolean('granted');
            $table->unsignedBigInteger('profile_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('actor_id');
            $table->string('reason', 255);
            $table->timestamp('created_at');
            $table->index(['user_id', 'app', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_access_events');
    }
};
