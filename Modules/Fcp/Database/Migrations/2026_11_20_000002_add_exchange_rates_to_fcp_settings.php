<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('fcp_settings', function (Blueprint $table) {
            $table->json('fx_rates')->nullable();
        });

        DB::table('fcp_settings')->where('id', 1)->update([
            'fx_rates' => json_encode(['AED' => '3.665'], JSON_THROW_ON_ERROR),
        ]);
    }

    public function down(): void
    {
        // Preserve the supervisor's exchange-rate settings.
    }
};
