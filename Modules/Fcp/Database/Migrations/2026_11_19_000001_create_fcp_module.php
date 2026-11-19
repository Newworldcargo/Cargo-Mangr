<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
return new class extends Migration {
    public function up(): void
    {
        Schema::create('fcp_settings', function (Blueprint $t) {
            $t->unsignedInteger('id')->primary(); $t->unsignedInteger('fee_bps')->default(200); $t->unsignedInteger('version')->default(1); $t->timestamps();
        });
        DB::table('fcp_settings')->insert(['id'=>1,'fee_bps'=>200,'version'=>1,'created_at'=>now(),'updated_at'=>now()]);
        Schema::create('fcp_transactions', function (Blueprint $t) {
            $t->bigIncrements('id'); $t->uuid('request_key')->unique(); $t->unsignedInteger('branch_id'); $t->unsignedInteger('client_id')->nullable();
            $t->string('client_name',160); $t->string('supplier_name',160); $t->string('route',10); $t->string('currency',3);
            $t->string('supplier_currency',3); $t->decimal('supplier_amount',16,2); $t->decimal('exchange_rate',24,12); $t->json('fx_snapshot');
            $t->decimal('amount',16,2); $t->unsignedInteger('fee_bps'); $t->decimal('handling_fee',16,2); $t->decimal('total_funds',16,2);
            $t->string('status',16)->default('pending'); $t->string('invoice_reference',100)->nullable(); $t->text('notes')->nullable();
            $t->unsignedInteger('created_by'); $t->unsignedInteger('version')->default(1); $t->unsignedInteger('paid_by')->nullable();
            $t->timestamp('received_at')->nullable(); $t->string('payment_reference',160)->nullable(); $t->timestamps();
            $t->index(['branch_id','created_at']); $t->index(['route','status']);
        });
        Schema::create('fcp_events', function (Blueprint $t) {
            $t->bigIncrements('id'); $t->unsignedBigInteger('transaction_id')->nullable()->index(); $t->unsignedInteger('actor_id');
            $t->string('event',40); $t->json('details'); $t->timestamp('created_at');
        });
        $group = DB::table('permission_groups')->where('name','fcp')->value('id') ?: DB::table('permission_groups')->insertGetId(['name'=>'fcp','created_at'=>now(),'updated_at'=>now()]);
        foreach (['view','create','confirm-paid','export','supervise'] as $action) {
            DB::table('permissions')->insertOrIgnore(['name'=>$action.'-fcp','guard_name'=>'web','permission_group_id'=>$group,'created_at'=>now(),'updated_at'=>now()]);
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
    public function down(): void { /* Financial history must not be deleted by a rollback. */ }
};
