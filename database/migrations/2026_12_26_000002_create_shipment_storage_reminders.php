<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateShipmentStorageReminders extends Migration
{
    public function up(): void
    {
        Schema::create('shipment_storage_reminders', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('shipment_id');
            $table->char('stay_key', 64);
            $table->string('milestone', 12);
            $table->unsignedBigInteger('outbound_message_id');
            $table->timestamp('created_at');
            $table->unique(['shipment_id', 'stay_key', 'milestone'], 'storage_notice_once_per_milestone');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_storage_reminders');
    }
}
