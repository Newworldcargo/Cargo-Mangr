<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('mobile_dispatch_events')) return;
        Schema::table('mobile_dispatch_events', function (Blueprint $t) {
            $t->unsignedInteger('expected_pieces')->nullable();
            $t->unsignedInteger('counted_pieces')->nullable();
            $t->string('evidence_note', 300)->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('mobile_dispatch_events')) return;
        Schema::table('mobile_dispatch_events', fn (Blueprint $t) =>
            $t->dropColumn(['expected_pieces', 'counted_pieces', 'evidence_note']));
    }
};
