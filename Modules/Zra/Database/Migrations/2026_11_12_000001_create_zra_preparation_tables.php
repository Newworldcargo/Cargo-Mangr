<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateZraPreparationTables extends Migration
{
    public function up()
    {
        Schema::create('zra_devices', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('branch_id');
            $table->string('environment', 12);
            $table->string('tpin', 10);
            $table->string('bhf_id', 3);
            $table->string('serial_number', 100);
            $table->string('sdc_id', 100)->nullable();
            $table->string('state', 24)->default('uninitialized');
            $table->longText('initialization')->nullable();
            $table->timestamp('initialized_at')->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'environment']);
            $table->unique(['environment', 'tpin', 'bhf_id', 'serial_number'], 'zra_device_identity');
        });
        Schema::create('zra_reference_responses', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('device_id');
            $table->string('dataset', 24);
            $table->string('requested_since', 14);
            $table->string('response_date', 14);
            $table->longText('response');
            $table->timestamp('created_at');
            $table->foreign('device_id')->references('id')->on('zra_devices')->onDelete('restrict');
            $table->index(['device_id', 'dataset']);
        });
        Schema::create('zra_documents', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('original_id')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->string('kind', 24);
            $table->string('state', 24)->default('prepared');
            $table->uuid('request_key')->unique();
            $table->string('source_key', 150)->unique();
            $table->char('fingerprint', 64);
            $table->longText('snapshot');
            $table->char('currency', 3);
            $table->unsignedBigInteger('total_minor');
            $table->unsignedBigInteger('tax_minor');
            $table->text('reason')->nullable();
            $table->string('sdc_id', 100)->nullable();
            $table->string('receipt_number', 50)->nullable();
            $table->longText('fiscal_response')->nullable();
            $table->timestamps();
            $table->foreign('invoice_id')->references('id')->on('billing_invoices')->onDelete('restrict');
            $table->foreign('original_id')->references('id')->on('zra_documents')->onDelete('restrict');
            $table->index(['branch_id', 'state']);
        });
        Schema::create('zra_document_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('document_id');
            $table->unsignedBigInteger('actor_id');
            $table->string('event', 40);
            $table->timestamp('created_at');
            $table->foreign('document_id')->references('id')->on('zra_documents')->onDelete('restrict');
        });
    }

    public function down()
    {
        throw new RuntimeException('Fiscal history requires an approved retention plan; automatic deletion is disabled.');
    }
}
