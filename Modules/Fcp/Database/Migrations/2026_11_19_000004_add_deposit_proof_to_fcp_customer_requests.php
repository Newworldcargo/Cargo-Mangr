<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('fcp_customer_requests', function (Blueprint $table) {
            $table->string('deposit_proof_path', 191)->nullable();
            $table->string('deposit_proof_name')->nullable();
            $table->string('deposit_proof_type', 32)->nullable();
            $table->string('deposit_proof_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        // Retain the evidence associated with submitted payment requests.
    }
};
