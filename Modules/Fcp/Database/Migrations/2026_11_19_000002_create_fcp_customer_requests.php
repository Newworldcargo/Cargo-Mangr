<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('fcp_customer_requests', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('client_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->uuid('submission_key');
            $table->string('supplier_name', 160);
            $table->string('supplier_email', 254)->nullable();
            $table->string('invoice_reference', 100);
            $table->string('route', 10);
            $table->string('currency', 3);
            $table->string('supplier_currency', 3);
            $table->decimal('amount', 16, 2);
            $table->string('notes', 600)->nullable();
            $table->string('fingerprint', 64);
            $table->timestamps();
            $table->unique(['client_id', 'submission_key'], 'fcp_customer_submission_unique');
            $table->index(['branch_id', 'id']);
        });
    }

    public function down(): void
    {
        // Retain customer submissions when rolling back application code.
    }
};
