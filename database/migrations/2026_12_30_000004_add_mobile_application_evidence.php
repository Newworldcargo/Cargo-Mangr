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
        Schema::table('mobile_applications', function (Blueprint $table) {
            $table->timestamp('phone_verified_at')->nullable();
        });
        Schema::create('mobile_application_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained('mobile_applications')->cascadeOnDelete();
            $table->string('kind', 24);
            $table->string('mime', 32);
            $table->longText('ciphertext');
            $table->unique(['application_id', 'kind']);
        });
    }

    public function down(): void
    {
        if (app()->environment('staging', 'testing')) {
            Schema::dropIfExists('mobile_application_documents');
            Schema::table('mobile_applications', fn (Blueprint $table) => $table->dropColumn('phone_verified_at'));
        }
    }
};
