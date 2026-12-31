<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddWarehouseReceiptDateToShipments extends Migration
{
    public function up()
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->timestamp('warehouse_received_at')->nullable();
            $table->index(['consignment_id', 'warehouse_received_at'], 'shipments_consignment_receipt_index');
        });
    }

    public function down()
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropIndex('shipments_consignment_receipt_index');
            $table->dropColumn('warehouse_received_at');
        });
    }
}
