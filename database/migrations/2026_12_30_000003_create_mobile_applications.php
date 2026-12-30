<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!app()->environment('staging', 'testing')) {
            return;
        }
        Schema::create('mobile_invite_uses', function (Blueprint $table) {
            $table->char('digest', 64)->primary();
            $table->timestamp('created_at');
        });
        Schema::create('mobile_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('app', 12);
            $table->string('kind', 12);
            $table->string('status', 24);
            $table->unsignedInteger('version');
            $table->text('payload');
            $table->string('feedback')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'app']);
            $table->index(['status', 'updated_at']);
        });
        Schema::create('mobile_application_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('application_id');
            $table->unsignedBigInteger('actor_id');
            $table->unsignedInteger('version');
            $table->string('status', 24);
            $table->string('reason')->nullable();
            $table->timestamp('created_at');
            $table->unique(['application_id', 'version']);
        });
        Schema::table('mobile_access_events', function (Blueprint $table) {
            $table->string('partner_organization', 120)->nullable();
        });
    }

    public function down(): void
    {
        if (!app()->environment('staging', 'testing')) {
            return;
        }
        Schema::table('mobile_access_events', function (Blueprint $table) {
            $table->dropColumn('partner_organization');
        });
        Schema::dropIfExists('mobile_application_events');
        Schema::dropIfExists('mobile_applications');
        Schema::dropIfExists('mobile_invite_uses');
    }
};
