<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Earlier onboarding migrations intentionally skipped production.
        if (!Schema::hasColumn('mobile_access_events', 'partner_organization')) {
            Schema::table('mobile_access_events', function (Blueprint $table) {
                $table->string('partner_organization', 120)->nullable();
            });
        }
        Schema::create('mobile_operator_sessions', function (Blueprint $table) {
            $table->char('device_hash', 64)->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 12);
            $table->unsignedBigInteger('access_version');
            $table->char('password_binding', 64);
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_operator_sessions');
        // Keep shared partner history, including values created by onboarding.
    }
};
