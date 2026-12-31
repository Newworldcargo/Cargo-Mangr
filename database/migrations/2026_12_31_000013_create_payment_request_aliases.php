<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('customer_portal_payment_request_aliases') || Schema::hasTable('portal_payment_request_aliases')) return;
        Schema::create('portal_payment_request_aliases', function (Blueprint $table) {
            $table->unsignedBigInteger('client_id');
            $table->uuid('request_key');
            $table->unsignedBigInteger('payment_intent_id')->index();
            $table->char('request_fingerprint', 64);
            $table->timestamp('created_at');
            $table->primary(['client_id', 'request_key']);
        });
    }

    public function down(): void
    {
        // Keep replay protection through rollback. Never discard unresolved request keys.
    }
};
