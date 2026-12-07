<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateZraEndpointChecks extends Migration
{
    public function up()
    {
        Schema::create('zra_endpoint_checks', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('branch_id');
            $table->string('environment', 12);
            $table->string('origin', 24);
            $table->string('reference', 100)->nullable();
            $table->string('endpoint', 120);
            $table->string('outcome', 40);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('result_code', 20)->nullable();
            $table->string('message', 500)->nullable();
            $table->longText('response')->nullable();
            $table->char('source_key', 64)->nullable()->unique();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->index(['environment', 'branch_id', 'started_at'], 'zra_endpoint_checks_scope');
        });
    }

    public function down()
    {
        throw new RuntimeException('Fiscal evidence cannot be automatically deleted.');
    }
}
