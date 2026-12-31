<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddReceivingWarehouseToShipments extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->unsignedBigInteger('warehouse_received_id')->nullable();
            $table->string('warehouse_received_name', 190)->nullable();
            $table->string('warehouse_received_code', 50)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropColumn(['warehouse_received_id', 'warehouse_received_name', 'warehouse_received_code']);
        });
    }
}
