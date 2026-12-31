<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('customer_portal_payment_request_aliases', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('client_id');
            $table->unsignedBigInteger('invoice_id');
            $table->uuid('request_key');
            $table->string('request_fingerprint', 64);
            $table->unsignedBigInteger('payment_intent_id');
            $table->timestamps();
            $table->unique(['client_id', 'request_key'], 'payment_request_alias_client_key');
            $table->index('payment_intent_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_portal_payment_request_aliases');
    }
};
