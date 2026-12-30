<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (app()->environment('staging', 'testing')) {
            Schema::table('mobile_applications', fn (Blueprint $table) => $table->char('email_binding', 64)->nullable());
        }
    }

    public function down(): void
    {
        if (app()->environment('staging', 'testing')) {
            Schema::table('mobile_applications', fn (Blueprint $table) => $table->dropColumn('email_binding'));
        }
    }
};
