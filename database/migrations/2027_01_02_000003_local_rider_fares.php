<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::create('local_rider_fares', function (Blueprint $t) {
            $t->unsignedBigInteger('shipment_id')->primary();
            $t->unsignedBigInteger('invoice_id')->unique();
            $t->unsignedBigInteger('assignment_id')->nullable()->unique();
            $t->unsignedBigInteger('rider_id')->nullable();
            $t->unsignedBigInteger('receipt_id')->nullable()->unique();
            $t->unsignedBigInteger('amount_minor');
            $t->unsignedInteger('rate_bps');
            $t->unsignedBigInteger('share_minor');
            $t->boolean('allow_direct');
            $t->boolean('external')->default(false);
            $t->string('method',24)->nullable();
            $t->timestamp('reported_at')->nullable();
            $t->timestamp('settled_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('local_rider_fares')->exists()) throw new RuntimeException('Preserve rider payment history.');
        Schema::dropIfExists('local_rider_fares');
    }
};
