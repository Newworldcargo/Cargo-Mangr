<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateBillingFiscalCredits extends Migration
{
    public function up()
    {
        Schema::create('billing_fiscal_credits', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('document_id')->unique();
            $table->unsignedBigInteger('invoice_id')->index();
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('tax_minor');
            $table->char('currency', 3);
            $table->unsignedBigInteger('created_by');
            $table->timestamp('created_at');
            $table->foreign('document_id')->references('id')->on('zra_documents')->onDelete('restrict');
            $table->foreign('invoice_id')->references('id')->on('billing_invoices')->onDelete('restrict');
        });
    }

    public function down()
    {
        throw new RuntimeException('Posted fiscal credits require an explicit retention plan; automatic deletion is disabled.');
    }
}
