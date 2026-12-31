<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('staging_live_collections', function (Blueprint $table) {
            $table->uuid('reference')->primary();
            $table->unsignedBigInteger('user_id');
            $table->string('role', 10);
            $table->unsignedBigInteger('amount_minor');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staging_live_collections');
    }
};
