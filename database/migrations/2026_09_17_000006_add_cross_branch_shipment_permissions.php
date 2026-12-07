<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('permissions') || !Schema::hasTable('roles')
            || !Schema::hasTable('role_has_permissions')) return;

        $groupId = DB::table('permission_groups')->where('name', 'shipments')->value('id');
        if (!$groupId) return;

        $permissionIds = [];
        foreach (['view-cross-branch-shipment-details', 'access-cross-branch-shipments',
            'collect-cross-branch-payments'] as $name) {
            $permissionIds[$name] = DB::table('permissions')->where('name', $name)->value('id')
                ?: DB::table('permissions')->insertGetId([
                    'name' => $name,
                    'guard_name' => 'web',
                    'permission_group_id' => $groupId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
        }

        $customerServiceRoleIds = DB::table('roles')
            ->whereRaw('LOWER(name) = ?', ['customer service'])->pluck('id');
        $cashierRoleIds = DB::table('roles')
            ->whereRaw('LOWER(name) IN (?, ?)', ['cashier', 'cashiers'])->pluck('id');

        foreach ($customerServiceRoleIds as $roleId) {
            $this->grant($roleId, $permissionIds['view-cross-branch-shipment-details']);
            $this->grant($roleId, $permissionIds['collect-cross-branch-payments']);
        }
        foreach ($cashierRoleIds as $roleId) {
            $this->grant($roleId, $permissionIds['access-cross-branch-shipments']);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function grant(int $roleId, int $permissionId): void
    {
        DB::table('role_has_permissions')->insertOrIgnore([
            'permission_id' => $permissionId,
            'role_id' => $roleId,
        ]);
    }

    public function down(): void
    {
        // Keep access grants to avoid silently blocking active operational roles.
    }
};
