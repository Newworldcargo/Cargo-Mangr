<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mobile_incident_ownership', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('incident_id');
            $t->unsignedBigInteger('actor_id');
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('action', 16);
            $t->string('note', 300)->nullable();
            $t->timestamp('created_at');
            $t->index(['incident_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_incident_ownership');
    }
};
