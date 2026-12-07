<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('fcp_transactions', function (Blueprint $table) {
            $table->string('supplier_email', 254)->nullable();
        });
    }

    public function down(): void
    {
        // Preserve supplier contact details.
    }
};
