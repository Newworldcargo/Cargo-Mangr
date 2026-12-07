<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('fcp_transactions', function (Blueprint $table) {
            $table->string('funding_proof_hash', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        // Preserve the deposit evidence that supports each recorded transaction.
    }
};
