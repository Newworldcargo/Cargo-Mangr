<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mobile_branch_counts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('assignment_id');
            $t->unsignedBigInteger('previous_id');
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('actor_id');
            $t->unsignedBigInteger('holder_id');
            $t->unsignedBigInteger('sender_id');
            $t->string('operation', 12);
            $t->string('state', 16);
            $t->string('shift', 50);
            $t->string('rack', 40);
            $t->string('observed_rack', 40);
            $t->string('observed_shift', 50);
            $t->unsignedInteger('expected');
            $t->unsignedInteger('counted');
            $t->string('note', 300)->nullable();
            $t->timestamp('created_at');
            $t->unique(['assignment_id', 'previous_id']);
            $t->index(['assignment_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_branch_counts');
    }
};
