<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('mobile_access_events', function (Blueprint $t) {
            $t->string('engagement', 12)->nullable();
        });
        Schema::create('operator_terms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('role', 10);
            $t->unsignedBigInteger('grant_id');
            $t->unsignedBigInteger('previous');
            $t->json('rules');
            $t->unsignedBigInteger('author');
            $t->unsignedBigInteger('reviewer')->nullable();
            $t->string('reason');
            $t->string('status', 12);
            $t->timestamps();
            $t->index(['user_id','role','status','id']);
        });
        Schema::create('operator_entries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('role', 10);
            $t->unsignedBigInteger('terms_id');
            $t->string('kind', 24);
            $t->string('reference', 100)->unique();
            $t->bigInteger('amount_minor');
            $t->dateTime('covered_until')->nullable();
            $t->timestamp('created_at');
            $t->index(['user_id','role','kind']);
        });
        Schema::create('operator_work_terms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('assignment_id');
            $t->unsignedBigInteger('user_id');
            $t->string('role', 10);
            $t->unsignedBigInteger('terms_id');
            $t->unsignedBigInteger('basis_minor')->nullable();
            $t->unsignedBigInteger('fee_minor');
            $t->unsignedBigInteger('commission_minor');
            $t->timestamp('created_at');
            $t->unique(['assignment_id','role']);
            $t->index(['user_id','role']);
        });
        Schema::create('operator_purchases', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('user_id');
            $t->string('role', 10);
            $t->unsignedBigInteger('terms_id');
            $t->unsignedBigInteger('amount_minor');
            $t->uuid('request_id');
            $t->string('fingerprint', 64);
            $t->string('status', 12);
            $t->timestamps();
            $t->unique(['user_id','role','request_id']);
        });
    }

    public function down(): void
    {
        Schema::table('mobile_access_events', fn (Blueprint $t) => $t->dropColumn('engagement'));
        foreach (['operator_purchases','operator_work_terms','operator_entries','operator_terms'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
