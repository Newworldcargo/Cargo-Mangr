<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!app()->environment('staging', 'testing')) return;
        Schema::create('mobile_message_reads', function (Blueprint $table) {
            $table->unsignedBigInteger('message_id');
            $table->string('role', 12);
            $table->unsignedBigInteger('user_id');
            $table->timestamp('read_at');
            $table->primary(['message_id', 'role', 'user_id']);
        });
    }

    public function down(): void
    {
        if (!app()->environment('staging', 'testing')) return;
        Schema::dropIfExists('mobile_message_reads');
    }
};
