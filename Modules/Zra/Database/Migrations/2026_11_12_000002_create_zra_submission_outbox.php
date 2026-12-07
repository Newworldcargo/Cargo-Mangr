<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateZraSubmissionOutbox extends Migration
{
    public function up()
    {
        Schema::table('zra_documents', function (Blueprint $table) {
            $table->string('environment', 12)->default('sandbox')->index();
        });
        Schema::create('zra_submissions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('document_id')->unique();
            $table->unsignedBigInteger('device_id');
            $table->unsignedBigInteger('created_by');
            $table->string('environment', 12);
            $table->string('cis_invoice_number', 50);
            $table->string('endpoint', 500);
            $table->longText('payload');
            $table->char('payload_hash', 64);
            $table->char('options_hash', 64);
            $table->longText('response')->nullable();
            $table->string('state', 24)->default('queued')->index();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error', 500)->nullable();
            $table->timestamp('queued_at');
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
            $table->unique(['device_id', 'cis_invoice_number'], 'zra_unique_fiscal_identity');
            $table->foreign('document_id')->references('id')->on('zra_documents')->onDelete('restrict');
            $table->foreign('device_id')->references('id')->on('zra_devices')->onDelete('restrict');
        });
    }

    public function down()
    {
        throw new RuntimeException('Fiscal submissions cannot be automatically deleted.');
    }
}
