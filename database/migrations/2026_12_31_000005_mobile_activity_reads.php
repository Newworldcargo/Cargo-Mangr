<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!app()->environment('staging', 'testing')) return;
        Schema::create('mobile_activity_reads', function (Blueprint $t) {
            $t->unsignedBigInteger('grant_id');
            $t->unsignedBigInteger('event_id');
            $t->timestamp('read_at');
            $t->primary(['grant_id', 'event_id']);
        });
    }

    public function down(): void
    {
        if (!app()->environment('staging', 'testing')) return;
        Schema::dropIfExists('mobile_activity_reads');
    }
};
