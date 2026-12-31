<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mobile_match_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shipment_id')->index();
            $table->unsignedBigInteger('active_shipment')->nullable()->unique();
            $table->unsignedBigInteger('actor_id');
            $table->unsignedInteger('mass_g');
            $table->string('fingerprint',64);
            $table->string('state',20);
            $table->unsignedBigInteger('assignment_id')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_match_requests');
    }
};
