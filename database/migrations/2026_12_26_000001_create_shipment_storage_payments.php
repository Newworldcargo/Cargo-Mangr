<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateShipmentStoragePayments extends Migration
{
    public function up(): void
    {
        Schema::create('shipment_storage_payments', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('shipment_id');
            $table->unsignedBigInteger('user_id');
            $table->char('stay_key', 64);
            $table->date('paid_through');
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('assessed_minor');
            $table->string('method', 30);
            $table->string('payment_reference', 100);
            $table->string('receipt_number', 40)->unique();
            $table->timestamps();
            $table->unique(['shipment_id', 'stay_key', 'paid_through'], 'storage_payment_by_stay_date');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('shipment_storage_payments')->exists()) {
            throw new \RuntimeException('Storage payment receipts must be retained.');
        }
        Schema::dropIfExists('shipment_storage_payments');
    }
}
