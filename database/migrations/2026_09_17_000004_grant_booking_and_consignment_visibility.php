<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('permissions') || !Schema::hasTable('model_has_permissions')) return;

        $permissionIds = DB::table('permissions')
            ->whereIn('name', ['view-online-bookings', 'view-consignments'])
            ->pluck('id');
        if ($permissionIds->isEmpty()) return;

        $userIds = collect();
        if (Schema::hasTable('staffs')) {
            $userIds = $userIds->merge(DB::table('staffs')
                ->where('is_archived', 0)->whereNotNull('user_id')->pluck('user_id'));
        }
        if (Schema::hasTable('branches')) {
            $userIds = $userIds->merge(DB::table('branches')
                ->where('is_archived', 0)->whereNotNull('user_id')->pluck('user_id'));
        }
        if (Schema::hasTable('users')) {
            $userIds = $userIds->merge(DB::table('users')->where('role', 1)->pluck('id'));
        }

        foreach ($userIds->filter()->unique() as $userId) {
            foreach ($permissionIds as $permissionId) {
                DB::table('model_has_permissions')->insertOrIgnore([
                    'permission_id' => $permissionId,
                    'model_type' => 'App\\Models\\User',
                    'model_id' => $userId,
                ]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Visibility grants are intentionally retained to avoid removing existing access.
    }
};
