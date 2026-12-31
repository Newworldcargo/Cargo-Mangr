<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateConsignmentPendingParcelAccessTable extends Migration
{
    public function up()
    {
        Schema::create('consignment_pending_parcel_access', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->foreignId('consignment_id')->constrained()->onDelete('cascade');
            $table->unsignedInteger('branch_id');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->timestamps();

            $table->primary(['user_id', 'consignment_id', 'branch_id'], 'pending_parcel_access_primary');
        });
    }

    public function down()
    {
        Schema::dropIfExists('consignment_pending_parcel_access');
    }
}
