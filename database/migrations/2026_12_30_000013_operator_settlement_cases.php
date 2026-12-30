<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('operator_settlement_cases', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('entry_id')->index();
            // Rejection frees the slot. Approval and reversal keep it permanently.
            $t->unsignedBigInteger('open_entry')->nullable()->unique();
            $t->unsignedBigInteger('grant_id');
            $t->string('kind', 16);
            $t->string('status', 16);
            $t->string('reason');
            $t->unsignedBigInteger('author');
            $t->unsignedBigInteger('reviewer')->nullable();
            $t->timestamps();
        });
        Schema::table('operator_entries', fn (Blueprint $t) => $t->index(['user_id','role','id'],'operator_statement'));
        Schema::table('operator_purchases', fn (Blueprint $t) => $t->index(['user_id','role','status'],'operator_unresolved'));
    }

    public function down(): void
    {
        Schema::table('operator_purchases', fn (Blueprint $t) => $t->dropIndex('operator_unresolved'));
        Schema::table('operator_entries', fn (Blueprint $t) => $t->dropIndex('operator_statement'));
        Schema::dropIfExists('operator_settlement_cases');
    }
};
