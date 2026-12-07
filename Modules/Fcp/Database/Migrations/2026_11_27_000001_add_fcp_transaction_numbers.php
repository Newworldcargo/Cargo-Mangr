<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('fcp_settings', function (Blueprint $table) {
            $table->unsignedBigInteger('next_transaction_number')->default(5578);
        });
        Schema::table('fcp_transactions', function (Blueprint $table) {
            $table->string('transaction_number', 24)->nullable()->unique();
        });
    }

    public function down(): void
    {
        // Preserve issued references and the next number.
    }
};
