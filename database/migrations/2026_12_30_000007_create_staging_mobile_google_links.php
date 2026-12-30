<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (app()->environment('staging', 'testing')) {
            Schema::create('staging_mobile_google_links', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id')->primary();
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
                $table->char('subject_hash', 64)->unique();
                $table->char('email_hash', 64);
                $table->timestamp('linked_at');
            });
        }
    }

    public function down(): void
    {
        if (app()->environment('staging', 'testing')) {
            Schema::dropIfExists('staging_mobile_google_links');
        }
    }
};
