<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('mobile_assignments', function (Blueprint $table) {
            $table->unsignedTinyInteger('rider_stars')->nullable();
            $table->timestamp('rider_rated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mobile_assignments', fn (Blueprint $table) =>
            $table->dropColumn(['rider_stars', 'rider_rated_at']));
    }
};
