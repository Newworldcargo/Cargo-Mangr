<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('roles') || !Schema::hasTable('permissions')
            || !Schema::hasTable('role_has_permissions')) return;

        $cashierRoleIds = DB::table('roles')->whereRaw('LOWER(name) IN (?, ?)', ['cashier', 'cashiers'])->pluck('id');
        if ($cashierRoleIds->isEmpty()) return;

        $operationalGroupIds = Schema::hasTable('permission_groups')
            ? DB::table('permission_groups')->where(function ($query) {
                $query->whereRaw('LOWER(name) LIKE ?', ['%shipment%'])
                    ->orWhereRaw('LOWER(name) LIKE ?', ['%transaction%'])
                    ->orWhereRaw('LOWER(name) LIKE ?', ['%payment%']);
            })->pluck('id')
            : collect();

        $permissionIds = DB::table('permissions')->where(function ($query) use ($operationalGroupIds) {
            $query->whereIn('permission_group_id', $operationalGroupIds)
                ->orWhere('name', 'like', '%shipment%')
                ->orWhere('name', 'like', '%payment%')
                ->orWhere('name', 'like', '%transaction%')
                ->orWhere('name', 'access-finance-transactions');
        })->whereNotIn('name', ['approve-refund-requests', 'refund-shipment-payment'])->pluck('id');

        $refundPermissionIds = DB::table('permissions')
            ->whereIn('name', ['approve-refund-requests', 'refund-shipment-payment'])
            ->pluck('id');
        DB::table('role_has_permissions')
            ->whereIn('role_id', $cashierRoleIds)
            ->whereIn('permission_id', $refundPermissionIds)
            ->delete();

        foreach ($cashierRoleIds as $roleId) {
            foreach ($permissionIds as $permissionId) {
                DB::table('role_has_permissions')->insertOrIgnore([
                    'permission_id' => $permissionId,
                    'role_id' => $roleId,
                ]);
            }
        }

        if (Schema::hasTable('staffs') && Schema::hasTable('model_has_roles')) {
            $cashierUserIds = DB::table('model_has_roles')
                ->whereIn('role_id', $cashierRoleIds)
                ->where('model_type', 'App\\Models\\User')
                ->pluck('model_id');
            DB::table('staffs')->whereIn('user_id', $cashierUserIds)->update(['can_collect_payments' => 1]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Access is retained to avoid silently blocking active cashiers on rollback.
    }
};
