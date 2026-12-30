<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('mobile_access_events', function (Blueprint $table) {
            $table->boolean('admin_confirmed')->default(false);
            $table->string('team_status', 16)->nullable();
        });
        Schema::create('shipment_team_requests', function (Blueprint $table) {
            $table->id();
            $table->string('app', 12);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('email');
            $table->string('name');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('requested_by');
            $table->unsignedBigInteger('edited_by')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('pending_key', 64)->nullable()->unique();
            $table->longText('payload')->nullable();
            $table->string('reason');
            $table->string('decision')->nullable();
            $table->timestamps();
            $table->index(['app', 'status', 'branch_id']);
            $table->index(['user_id', 'app']);
        });
        foreach (['drivers' => ['approve','suspend'], 'partners' => ['manage','view','create','edit','delete','approve','suspend']] as $group => $actions) {
            $id = DB::table('permission_groups')->where('name', $group)->value('id')
                ?: DB::table('permission_groups')->insertGetId(['name' => $group, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($actions as $action) {
                DB::table('permissions')->insertOrIgnore(['name' => $action.'-'.$group, 'guard_name' => 'web',
                    'permission_group_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_team_requests');
        Schema::table('mobile_access_events', function (Blueprint $table) {
            $table->dropColumn(['admin_confirmed', 'team_status']);
        });
    }

};
