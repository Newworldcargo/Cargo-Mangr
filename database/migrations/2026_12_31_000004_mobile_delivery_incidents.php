<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mobile_delivery_incidents', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('assignment_id')->index();
            $t->unsignedBigInteger('open_assignment')->nullable()->unique();
            $t->unsignedBigInteger('report_event')->unique();
            $t->string('issue', 32);
            $t->string('custodian', 12)->nullable();
            $t->string('status', 24);
            $t->dateTime('review_by');
            $t->string('decision_note', 300)->nullable();
            $t->timestamps();
            $t->index(['status', 'review_by']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_delivery_incidents');
    }
};
