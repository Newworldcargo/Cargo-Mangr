<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('customer_portal_payment_methods', function (Blueprint $table) {
            $table->text('mobile_details')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customer_portal_payment_methods', function (Blueprint $table) {
            $table->dropColumn('mobile_details');
        });
    }
};
