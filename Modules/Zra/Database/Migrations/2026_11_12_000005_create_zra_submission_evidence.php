<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateZraSubmissionEvidence extends Migration
{
    public function up()
    {
        Schema::table('zra_documents', function (Blueprint $table) {
            $table->unique(['environment','sdc_id','receipt_number'], 'zra_unique_accepted_receipt');
        });
        Schema::table('zra_submissions', function (Blueprint $table) {
            $table->timestamp('checking_at')->nullable();
            $table->unsignedBigInteger('active_evidence_id')->nullable();
        });
        Schema::create('zra_submission_evidence', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('submission_id');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->unsignedInteger('attempt');
            $table->string('operation', 30);
            $table->string('outcome', 40);
            $table->char('request_hash', 64)->nullable();
            $table->longText('request')->nullable();
            $table->longText('response')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('result_code', 20)->nullable();
            $table->string('message', 500)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->foreign('submission_id')->references('id')->on('zra_submissions')->onDelete('restrict');
            $table->index(['submission_id', 'id']);
        });
    }

    public function down() { throw new RuntimeException('Fiscal evidence cannot be automatically deleted.'); }
}
