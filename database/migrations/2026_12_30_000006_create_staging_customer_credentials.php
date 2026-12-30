<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (app()->environment('staging', 'testing')) {
            Schema::create('staging_customer_credentials', function (Blueprint $table) {
                // Shared primary key with users. Never store an administrator hash here.
                $table->unsignedBigInteger('id')->primary();
                $table->foreign('id')->references('id')->on('users')->cascadeOnDelete();
                $table->unsignedInteger('client_id')->unique();
                $table->string('email')->unique();
                $table->string('password')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        if (app()->environment('staging', 'testing')) {
            Schema::dropIfExists('staging_customer_credentials');
        }
    }
};
