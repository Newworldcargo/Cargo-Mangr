<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration {
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            'name' => 'edit-exchange-rates-fcp',
            'guard_name' => 'web',
            'permission_group_id' => DB::table('permission_groups')->where('name', 'fcp')->value('id'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        DB::table('permissions')->where('name', 'edit-exchange-rates-fcp')->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
