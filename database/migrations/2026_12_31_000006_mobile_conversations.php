<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!app()->environment('staging', 'testing')) return;
        Schema::create('mobile_messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('assignment_id');
            $t->unsignedBigInteger('user_id');
            $t->string('actor', 12);
            $t->string('action', 16);
            $t->unsignedBigInteger('review_id')->nullable();
            $t->uuid('request_id');
            $t->uuid('receipt')->unique();
            $t->text('body')->nullable();
            $t->timestamp('created_at');
            $t->timestamp('relayed_at')->nullable();
            $t->unique(['assignment_id', 'actor', 'user_id', 'request_id'], 'message_replay');
            $t->index(['assignment_id', 'id']);
            $t->index(['relayed_at', 'id']);
        });
        Schema::create('mobile_support_reviews', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('assignment_id')->index();
            $t->unsignedBigInteger('open_assignment')->nullable()->unique();
            $t->unsignedBigInteger('request_message')->unique();
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->unsignedBigInteger('closing_message')->nullable();
            $t->timestamp('review_by')->index();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        if (!app()->environment('staging', 'testing')) return;
        Schema::dropIfExists('mobile_support_reviews');
        Schema::dropIfExists('mobile_messages');
    }
};
