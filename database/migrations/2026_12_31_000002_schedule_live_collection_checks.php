<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('staging_live_collections', function (Blueprint $table) {
            $table->dateTime('next_check_at')->nullable()->index();
        });
        DB::table('staging_live_collections')->update(['next_check_at' => now()->addMinute()]);
    }

    public function down(): void
    {
        Schema::table('staging_live_collections', function (Blueprint $table) {
            $table->dropIndex(['next_check_at']);
            $table->dropColumn('next_check_at');
        });
    }
};
