<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['fcp_customer_requests', 'fcp_transactions'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('supplier_phone', 16)->nullable();
            });
        }
    }

    public function down(): void
    {
        // Preserve supplier contact details.
    }
};
