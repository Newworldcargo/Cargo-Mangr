<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('support_case_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('support_id');
            $table->unsignedBigInteger('author_id');
            $table->boolean('from_support');
            $table->text('body');
            $table->timestamp('created_at');
            $table->index(['support_id','id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_case_messages');
    }
};
