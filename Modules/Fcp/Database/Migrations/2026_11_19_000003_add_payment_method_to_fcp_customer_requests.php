<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('fcp_customer_requests', function (Blueprint $table) {
            $table->string('payment_method', 24)->nullable();
        });
    }

    public function down(): void
    {
        // Retain payment preferences recorded on submitted requests.
    }
};
