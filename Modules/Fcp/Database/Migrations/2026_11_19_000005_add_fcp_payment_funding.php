<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('fcp_customer_requests', function (Blueprint $table) {
            $table->json('deposit_quote')->nullable();
            $table->unsignedBigInteger('funded_transaction_id')->nullable();
        });
        Schema::table('fcp_transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_request_id')->nullable()->unique();
            $table->string('funding_method', 24)->nullable();
            $table->string('funding_reference', 255)->nullable();
            $table->timestamp('funded_at')->nullable();
        });
        Schema::create('fcp_payment_attempts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('customer_request_id');
            $table->uuid('reference')->unique();
            $table->uuid('request_key');
            $table->string('fingerprint', 64);
            $table->json('quote');
            $table->string('method', 24);
            $table->string('environment', 100);
            $table->string('status', 24);
            $table->text('checkout_url')->nullable();
            $table->string('provider_reference', 255)->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
            $table->unique(['customer_request_id', 'request_key'], 'fcp_attempt_request_key');
            $table->index(['status', 'last_checked_at'], 'fcp_attempt_reconcile');
        });
    }

    public function down(): void
    {
        // Preserve the funding and payment history.
    }
};
