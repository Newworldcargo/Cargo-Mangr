<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('operational_report_entries', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('branch_id');
            $table->string('kind', 20);
            $table->string('reference', 100);
            $table->date('event_date');
            $table->date('resolved_date')->nullable();
            $table->unsignedInteger('client_id')->nullable();
            $table->unsignedInteger('officer_id')->nullable();
            $table->unsignedInteger('driver_id')->nullable();
            $table->string('cargo_mode', 10)->nullable();
            $table->string('market', 30)->nullable();
            $table->string('destination', 100)->nullable();
            $table->string('entry_type', 30)->nullable();
            $table->string('status', 20)->nullable();
            $table->string('currency', 3)->nullable();
            $table->decimal('amount', 16, 2)->nullable();
            $table->json('details');
            $table->unsignedInteger('created_by');
            $table->unsignedInteger('updated_by');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['branch_id', 'kind', 'reference'], 'report_entry_reference_unique');
            $table->index(['kind', 'branch_id', 'event_date'], 'report_entry_period');
            $table->index(['kind', 'branch_id', 'resolved_date'], 'report_entry_resolved');
        });
        $group = DB::table('permission_groups')->where('name', 'reports')->value('id')
            ?: DB::table('permission_groups')->insertGetId(['name' => 'reports', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['customer-care', 'copperbelt-deliveries', 'storage-fees'] as $report) {
            foreach (['view', 'manage', 'export'] as $action) {
                DB::table('permissions')->insertOrIgnore(['name' => $action.'-'.$report.'-reports', 'guard_name' => 'web', 'permission_group_id' => $group, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        // Existing report viewers may read the new reports; writing and exporting remain separate grants.
        $roles = DB::table('role_has_permissions')->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')->where('permissions.name', 'view-nwc-reports')->pluck('role_id');
        foreach (DB::table('permissions')->whereIn('name', ['view-customer-care-reports', 'view-copperbelt-deliveries-reports', 'view-storage-fees-reports'])->pluck('id') as $permission) {
            foreach ($roles as $role) DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $permission]);
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Registers are audit records and must not be dropped by a rollback.
    }
};
