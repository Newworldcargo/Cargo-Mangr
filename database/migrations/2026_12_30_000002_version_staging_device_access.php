<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (app()->environment('staging', 'testing')) {
            Schema::table('staging_mobile_grants', function (Blueprint $table) {
                $table->unsignedBigInteger('access_version')->default(0);
            });
        }
    }

    public function down(): void
    {
        if (app()->environment('staging', 'testing')) {
            Schema::table('staging_mobile_grants', fn (Blueprint $table) => $table->dropColumn('access_version'));
        }
    }
};
