<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

class RegisterZraPermissions extends Migration
{
    public function up()
    {
        $group = DB::table('permission_groups')->where('name', 'zra')->value('id');
        if (!$group) $group = DB::table('permission_groups')->insertGetId(['name' => 'zra', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['view-zra-documents', 'manage-zra-documents', 'approve-zra-credit-notes'] as $name) {
            DB::table('permissions')->insertOrIgnore(['name' => $name, 'guard_name' => 'web', 'permission_group_id' => $group, 'created_at' => now(), 'updated_at' => now()]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down() {}
}
