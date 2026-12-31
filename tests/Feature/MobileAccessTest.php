<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Entities\Client;
use Modules\Cargo\Entities\Driver;
use Modules\Cargo\Entities\Shipment;
use Modules\Cargo\Services\ShipmentOperationAccessService;
use Modules\Cargo\Services\BranchAccessService;
use Spatie\Permission\Models\Permission;
use Illuminate\Validation\ValidationException;
use Modules\Cargo\Entities\Branch;
use Modules\Cargo\Services\ProfileDeletionService;
use Modules\Cargo\Entities\Staff;
use Modules\Users\Services\MobileAccess;
use Tests\TestCase;

class MobileAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $user;
    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->identity(1);
        $this->user = $this->identity(0);
        $this->branch = Branch::create(['name' => 'Branch', 'email' => 'branch@example.test', 'code' => 909, 'user_id' => $this->admin->id]);
        Staff::create(['user_id' => $this->user->id, 'branch_id' => $this->branch->id, 'code' => 701, 'responsible_mobile' => '123456789']);
        config(['mobile_staging.agent' => [], 'mobile_staging.driver' => []]);
    }

    private function identity(int $role): User
    {
        return User::create(['name' => 'Test user', 'role' => $role, 'verified' => true,
            'email' => uniqid().'@example.test', 'password' => bcrypt('fixture')]);
    }

    private function input(): array
    {
        return ['branch_id' => $this->branch->id, 'version' => 0, 'reason' => 'Reviewed test record',
            'action' => 'grant', 'responsible_mobile' => '977123456', 'country_code' => '260',
            'responsible_name' => 'Test', 'national_id' => 'test-only', 'confirm_link' => 1];
    }

    private function endpoint(string $app): string
    {
        return route('users.mobile-access.store', [$this->user->id, $app]);
    }

    private function login(string $app)
    {
        return $this->postJson('/api/v1/mobile/'.$app.'/auth/login', ['identifier' => $this->user->email, 'password' => 'fixture']);
    }

    public function test_admin_screen_supports_exact_lookup_and_history(): void
    {
        $this->actingAs($this->admin);
        $this->post(route('users.mobile-access'), ['identity' => $this->user->email])->assertRedirect(route('users.mobile-access', ['identity' => $this->user->id]));
        $this->get(route('users.mobile-access', ['identity' => $this->user->id]))->assertOk()->assertSee('Grant Agent access')->assertSee('Grant Driver access');
        $this->post($this->endpoint('agent'), $this->input())->assertRedirect();
        $this->get(route('users.mobile-access', ['identity' => $this->user->id]))->assertOk()->assertSee('Revoke Agent access')->assertSee('Reviewed test record');
    }

    public function test_independent_sessions_and_revocation_survive_regrant(): void
    {
        $this->login('agent')->assertStatus(401);
        $before = $this->user->password;
        $access = app(MobileAccess::class);
        foreach (['agent','driver'] as $app) {
            $access->decide($this->admin, $this->user->id, $app, $this->input());
            $tokens[$app] = $this->login($app)->assertOk()->json('data.access_token');
        }
        $this->assertSame(0, (int) $this->user->refresh()->role);
        $this->assertSame($before, $this->user->password);
        $this->assertDatabaseCount('drivers', 1);
        $this->withToken($tokens['agent'])->getJson('/api/v1/mobile/driver/auth/me')->assertStatus(401);
        foreach (['revoke','grant'] as $action) {
            $version = $access->latest($this->user->id, 'agent')->id;
            $access->decide($this->admin, $this->user->id, 'agent', ['action' => $action, 'version' => $version] + $this->input());
            $this->withToken($tokens['agent'])->getJson('/api/v1/mobile/agent/auth/me')->assertStatus(401);
            $this->withToken($tokens['driver'])->getJson('/api/v1/mobile/driver/auth/me')->assertOk();
        }
        $this->login('agent')->assertOk();
        $this->assertDatabaseCount('mobile_access_events', 4);
    }

    public function test_mobile_grants_and_revocations_preserve_staff_permissions_and_branch_scope(): void
    {
        $group = DB::table('permission_groups')->insertGetId(['name' => 'mobile-compatibility']);
        Permission::firstOrCreate(['name' => 'manage-dispatch', 'guard_name' => 'web'], ['permission_group_id' => $group]);
        $this->user->givePermissionTo('manage-dispatch');
        $branches = app(BranchAccessService::class);
        $access = app(MobileAccess::class);
        $password = $this->user->password;
        foreach (['grant', 'revoke'] as $action) {
            foreach (['agent', 'driver'] as $app) {
                $version = $access->latest($this->user->id, $app)->id ?? 0;
                $access->decide($this->admin, $this->user->id, $app,
                    ['action' => $action, 'version' => $version] + $this->input());
                $staff = $this->user->fresh();
                $this->assertSame(User::STAFF, (int) $staff->role);
                $this->assertSame($password, $staff->password);
                $this->assertSame(['manage-dispatch'], $staff->getAllPermissions()->pluck('name')->all());
                $this->assertSame([$this->branch->id], $branches->branchIdsFor($staff)->values()->all());
            }
        }
    }

    public function test_customer_retains_profile_and_partner_session_when_driver_access_is_revoked(): void
    {
        $this->user = $this->identity(4);
        $client = Client::create(['name' => 'Customer', 'email' => $this->user->email,
            'user_id' => $this->user->id, 'is_archived' => 0, 'code' => 987,
            'responsible_mobile' => '+260970000000']);
        $customer = $this->withHeader('X-NWC-Mobile-Client', '1')->postJson('/api/v1/auth/login',
            ['identifier' => $this->user->email, 'password' => 'fixture'])
            ->assertOk()->json('meta.mobileSession.token');
        $this->assertNotEmpty($customer);
        $access = app(MobileAccess::class);
        $access->decide($this->admin, $this->user->id, 'agent',
            ['partner_organization' => 'Test partner'] + $this->input());
        $access->decide($this->admin, $this->user->id, 'driver', $this->input());
        $agent = $this->login('agent')->assertOk()->json('data.access_token');
        $driver = $this->login('driver')->assertOk()->json('data.access_token');
        $this->withToken($customer)->getJson('/api/v1/mobile/driver/auth/me')->assertUnauthorized();
        $this->withToken($driver)->getJson('/api/v1/mobile/driver/auth/me')->assertOk();
        $access->decide($this->admin, $this->user->id, 'driver', [
            'action' => 'revoke', 'version' => $access->latest($this->user->id, 'driver')->id,
            'reason' => 'End driver assignment',
        ]);
        $this->withToken($driver)->getJson('/api/v1/mobile/driver/auth/me')->assertUnauthorized();
        $this->withToken($agent)->getJson('/api/v1/mobile/agent/auth/me')->assertOk();
        $this->withToken($customer)->getJson('/api/v1/profile')->assertOk()->assertJsonPath('data.email', $this->user->email);
        $this->assertSame(4, (int) $this->user->refresh()->role);
        $this->assertSame($this->user->id, (int) $client->refresh()->user_id);
    }

    private function assignedDelivery(int $role = 4): array
    {
        $this->user = $this->identity($role);
        if ($role === 4) {
            Client::create(['name' => 'Customer', 'email' => $this->user->email,
                'user_id' => $this->user->id, 'is_archived' => 0, 'code' => 987,
                'responsible_mobile' => '+260970000000']);
        }
        app(MobileAccess::class)->decide($this->admin, $this->user->id, 'driver', $this->input());
        $driver = Driver::where('user_id', $this->user->id)->sole();
        $shipment = Shipment::create([
            'code' => 'ASSIGNED', 'branch_id' => $this->branch->id, 'captain_id' => $driver->id,
            'status_id' => Shipment::CAPTAIN_ASSIGNED_STATUS, 'type' => Shipment::DROPOFF,
            'shipping_date' => now()->toDateString(),
        ]);
        $token = $this->login('driver')->assertOk()->json('data.access_token');
        $this->withToken($token)->getJson('/api/v1/mobile/driver/auth/me')->assertOk();
        return [$shipment, $token, '/api/v1/mobile/driver/deliveries/'.$shipment->id];
    }

    /** @dataProvider driverRoles */
    public function test_driver_pilot_keeps_web_policy_and_limits_response(int $role): void
    {
        [$shipment, $token, $path] = $this->assignedDelivery($role);
        $web = app(ShipmentOperationAccessService::class);
        $this->assertSame($role === 5, $web->canOperate($this->user, $shipment, 'deliverd-shipments'));
        $this->withToken($token)->getJson($path)->assertNotFound();
        config(['mobile_staging.driver_delivery_user_id' => $this->user->id]);
        $this->withToken($token)->getJson($path)->assertOk()->assertExactJson(['data' => [
            'id' => $shipment->id, 'code' => 'ASSIGNED', 'status_id' => Shipment::CAPTAIN_ASSIGNED_STATUS,
        ]]);
        $this->assertSame($role, (int) $this->user->refresh()->role);
        $this->assertSame($role === 5, $web->canOperate($this->user, $shipment, 'deliverd-shipments'));
    }

    public static function driverRoles(): array
    {
        return ['customer with driver grant' => [4], 'dedicated driver' => [5]];
    }

    public function test_driver_pilot_rechecks_assignment_branch_and_grant(): void
    {
        [$shipment, $token, $path] = $this->assignedDelivery();
        config(['mobile_staging.driver_delivery_user_id' => $this->user->id]);
        $this->getJson($path)->assertOk();
        $other = Branch::create(['name' => 'Other', 'code' => 910, 'email' => 'other@example.test',
            'user_id' => $this->identity(3)->id]);
        $shipment->update(['status_id' => Shipment::DELIVERED_STATUS]);
        $this->getJson($path)->assertNotFound();
        $shipment->update(['status_id' => Shipment::CAPTAIN_ASSIGNED_STATUS, 'branch_id' => $other->id]);
        $this->getJson($path)->assertNotFound();
        $shipment->update(['branch_id' => $this->branch->id, 'captain_id' => null]);
        $this->getJson($path)->assertNotFound();
        $shipment->update(['captain_id' => Driver::where('user_id', $this->user->id)->value('id')]);
        $this->getJson($path)->assertOk();
        $access = app(MobileAccess::class);
        foreach (['revoke', 'grant'] as $action) {
            $access->decide($this->admin, $this->user->id, 'driver', [
                'action' => $action, 'version' => $access->latest($this->user->id, 'driver')->id,
            ] + $this->input());
            $this->withToken($token)->getJson($path)->assertUnauthorized();
        }
        $new = $this->login('driver')->assertOk()->json('data.access_token');
        $this->withToken($new)->getJson($path)->assertOk();
        Driver::where('user_id', $this->user->id)->update(['is_archived' => 1]);
        $this->getJson($path)->assertUnauthorized();
    }

    public function test_driver_pilot_rejects_password_change_and_logout(): void
    {
        [, $token, $path] = $this->assignedDelivery();
        config(['mobile_staging.driver_delivery_user_id' => $this->user->id]);
        $this->withToken($token)->getJson($path)->assertOk();
        $this->postJson('/api/v1/mobile/driver/auth/logout')->assertNoContent();
        $this->getJson($path)->assertUnauthorized();
        $new = $this->login('driver')->assertOk()->json('data.access_token');
        $this->withToken($new)->getJson($path)->assertOk();
        $this->user->update(['password' => bcrypt('new-fixture')]);
        $this->getJson($path)->assertUnauthorized();
    }

    public function test_driver_pilot_rejects_archived_branch_and_missing_profile(): void
    {
        [, $token, $path] = $this->assignedDelivery();
        config(['mobile_staging.driver_delivery_user_id' => $this->user->id]);
        $this->withToken($token)->getJson($path)->assertOk();
        $this->branch->update(['is_archived' => 1]);
        $this->getJson($path)->assertUnauthorized();
        $this->branch->update(['is_archived' => 0]);
        Driver::where('user_id', $this->user->id)->update(['user_id' => $this->identity(5)->id]);
        $this->getJson($path)->assertUnauthorized();
    }

    public function test_driver_pilot_denies_other_apps_users_and_production(): void
    {
        [, $token, $path] = $this->assignedDelivery();
        config(['mobile_staging.driver_delivery_user_id' => $this->admin->id]);
        $this->getJson($path)->assertNotFound();
        config(['mobile_staging.driver_delivery_user_id' => $this->user->id]);
        $this->withToken('')->getJson($path)->assertUnauthorized();
        app(MobileAccess::class)->decide($this->admin, $this->user->id, 'agent',
            ['partner_organization' => 'Test partner'] + $this->input());
        $agent = $this->login('agent')->assertOk()->json('data.access_token');
        $this->withToken($agent)->getJson($path)->assertUnauthorized();
        $this->withToken($token)->getJson($path)->assertOk();
        $this->app->detectEnvironment(fn () => 'production');
        $this->getJson($path)->assertNotFound();
    }

    public function test_staff_cannot_grant_and_impersonation_cannot_manage_access(): void
    {
        $this->actingAs($this->user)->get(route('users.mobile-access'))->assertForbidden();
        $this->actingAs($this->user)->postJson($this->endpoint('driver'), $this->input())->assertForbidden();
        $this->actingAs($this->admin)->withSession(['impersonator_id'=>77])->postJson($this->endpoint('agent'), $this->input())->assertForbidden();
        $this->assertDatabaseCount('mobile_access_events', 0);
    }

    public function test_invalid_branch_stale_decision_and_lost_staff_access(): void
    {
        $this->actingAs($this->admin);
        $this->postJson($this->endpoint('agent'), ['branch_id'=>999999] + $this->input())->assertStatus(422);
        $this->user->update(['role'=>2]);
        $this->postJson($this->endpoint('agent'), $this->input())->assertRedirect();
        $this->postJson($this->endpoint('agent'), $this->input())->assertStatus(409);
        $this->login('agent')->assertOk();
        Staff::where('user_id', $this->user->id)->update(['is_archived'=>1]);
        $this->login('agent')->assertStatus(401);
    }

    public function test_driver_link_is_atomic_and_requires_verified_user(): void
    {
        $this->actingAs($this->admin);
        $this->user->update(['verified'=>false]);
        $this->postJson($this->endpoint('driver'), $this->input())->assertStatus(422);
        $this->assertDatabaseCount('drivers', 0);
        $this->user->update(['verified'=>true, 'role'=>4]);
        $this->postJson($this->endpoint('driver'), ['confirm_link'=>0]+$this->input())->assertStatus(422);
        $this->postJson($this->endpoint('driver'), $this->input())->assertRedirect();
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('drivers', 1);
        $this->login('driver')->assertOk();
        $this->login('agent')->assertStatus(401);
    }

    public function test_production_denies_preview_even_after_approval(): void
    {
        $access = app(MobileAccess::class);
        $access->decide($this->admin, $this->user->id, 'agent', $this->input());
        $this->app['env'] = 'production';
        $this->assertNull($access->version($this->user, 'agent'));
        $this->actingAs($this->admin)->get(route('users.mobile-access'))->assertNotFound();
        $this->login('agent')->assertNotFound();
    }

    public function test_agent_must_be_revoked_before_staff_removal(): void
    {
        $access = app(MobileAccess::class);
        $access->decide($this->admin, $this->user->id, 'agent', $this->input());
        $staffId = Staff::where('user_id', $this->user->id)->value('id');
        $deletion = app(ProfileDeletionService::class);
        try {
            $deletion->deleteStaff([$staffId]);
            $this->fail('Active grant should block deletion');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('identity', $e->errors());
        }
        $access->decide($this->admin, $this->user->id, 'agent', [
            'version' => $access->latest($this->user->id, 'agent')->id,
            'action' => 'revoke', 'reason' => 'Left team',
        ]);
        $deletion->deleteStaff([$staffId]);
        $this->assertDatabaseMissing('staffs', ['id' => $staffId]);
        $this->assertDatabaseHas('users', ['id' => $this->user->id]);
    }

    public function test_revocation_overrides_preview_allowlist(): void
    {
        $this->user->update(['role' => 2]);
        config(['mobile_staging.agent' => [(string) $this->user->id]]);
        $this->login('agent')->assertOk();
        app(MobileAccess::class)->decide($this->admin, $this->user->id, 'agent',
            ['action' => 'revoke'] + $this->input());
        $this->login('agent')->assertStatus(401);
    }

    public function test_admin_cannot_grant_self_or_assign_another_administrator(): void
    {
        $this->actingAs($this->admin);
        $this->postJson(route('users.mobile-access.store', [$this->admin->id, 'driver']), $this->input())->assertForbidden();
        $this->user->update(['role' => 1]);
        $this->postJson($this->endpoint('driver'), $this->input())->assertStatus(422);
        $this->assertDatabaseCount('drivers', 0);
    }

    public function test_production_session_rollout_is_separate_from_preview_and_admin_only_mode(): void
    {
        $this->user->update(['role'=>2]);
        config(['mobile_staging.agent'=>[(string)$this->user->id]]);
        $qa = $this->login('agent')->assertOk()->json('data.access_token');
        $this->app['env'] = 'production';
        config(['app.debug'=>false, 'app.url'=>'https://admin.example.test',
            'mobile_release.origin'=>'https://admin.example.test', 'cache.default'=>'file',
            'mobile_release.access_admin'=>true, 'mobile_release.operator_sessions'=>false]);
        $access = app(MobileAccess::class);
        $this->assertNull($access->version($this->user, 'agent'));
        $this->login('agent')->assertNotFound();
        $access->decide($this->admin, $this->user->id, 'agent', $this->input());
        config(['mobile_release.operator_sessions'=>true]);
        $me = fn ($token, $role='agent') => $this->getJson("/api/v1/mobile/$role/auth/me", ['Authorization'=>'Bearer '.$token]);
        $me($qa)->assertUnauthorized();
        $token = $this->login('agent')->assertOk()->json('data.access_token');
        $this->assertDatabaseCount('mobile_operator_sessions', 1);
        $me($token)->assertOk();
        $me($token,'driver')->assertUnauthorized();
        $this->postJson('/api/v1/mobile/agent/auth/password/forgot',[])->assertNotFound();
        $this->assertFalse(\Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant::enabled());
        config(['app.debug'=>true]);
        $me($token)->assertNotFound();
        config(['app.debug'=>false, 'mobile_release.origin'=>'https://other.example.test']);
        $me($token)->assertNotFound();
        config(['mobile_release.origin'=>config('app.url')]);
        $this->postJson('/api/v1/mobile/agent/auth/logout', [], ['Authorization'=>'Bearer '.$token])->assertNoContent();
        $me($token)->assertUnauthorized();
        $this->assertDatabaseCount('mobile_operator_sessions', 0);
    }

    public function test_production_grants_expire_and_obey_role_changes(): void
    {
        $this->app['env'] = 'production';
        config(['app.debug'=>false, 'app.url'=>'https://admin.example.test',
            'mobile_release.origin'=>'https://admin.example.test', 'cache.default'=>'file',
            'mobile_release.access_admin'=>true, 'mobile_release.operator_sessions'=>true]);
        $access = app(MobileAccess::class);
        $access->decide($this->admin, $this->user->id, 'driver', $this->input());
        $token = $this->login('driver')->assertOk()->json('data.access_token');
        $me = fn () => $this->getJson('/api/v1/mobile/driver/auth/me', ['Authorization'=>'Bearer '.$token]);
        $me()->assertOk();
        DB::table('mobile_operator_sessions')->update(['expires_at'=>now()->subMinute()]);
        $me()->assertUnauthorized();
        $second = $this->login('driver')->assertOk()->json('data.access_token');
        $access->decide($this->admin, $this->user->id, 'driver',
            ['version'=>$access->latest($this->user->id,'driver')->id,'action'=>'revoke'] + $this->input());
        $this->getJson('/api/v1/mobile/driver/auth/me', ['Authorization'=>'Bearer '.$second])->assertUnauthorized();
    }

    public function test_production_upgrades_without_the_preview_onboarding_tables(): void
    {
        $this->app['env'] = 'production';
        $migration = require database_path('migrations/2026_12_31_000011_mobile_operator_sessions.php');
        $migration->down();
        \Illuminate\Support\Facades\Schema::drop('mobile_applications');
        \Illuminate\Support\Facades\Schema::drop('staging_mobile_grants');
        \Illuminate\Support\Facades\Schema::table('mobile_access_events', fn ($t) => $t->dropColumn('partner_organization'));
        $migration->up();
        config(['app.debug'=>false, 'app.url'=>'https://admin.example.test',
            'mobile_release.origin'=>'https://admin.example.test', 'cache.default'=>'file',
            'mobile_release.access_admin'=>true, 'mobile_release.operator_sessions'=>true]);
        $access = app(MobileAccess::class);
        $access->decide($this->admin, $this->user->id, 'agent', $this->input());
        $this->assertNotNull($access->version($this->user, 'agent'));
        $this->user->two_factor_secret = 'test';
        $this->assertNull($access->version($this->user, 'agent'));
        $this->user->refresh();
        $token = $this->login('agent')->assertOk()->json('data.access_token');
        $this->user->update(['password'=>bcrypt('replacement')]);
        $this->getJson('/api/v1/mobile/agent/auth/me', ['Authorization'=>'Bearer '.$token])->assertUnauthorized();
    }

    public function test_production_operator_reads_require_fresh_grants_and_cannot_post(): void
    {
        $this->app['env'] = 'production';
        config(['app.debug'=>false, 'app.url'=>'https://admin.example.test',
            'mobile_release.origin'=>'https://admin.example.test', 'cache.default'=>'file',
            'mobile_release.access_admin'=>true, 'mobile_release.operator_sessions'=>true,
            'mobile_release.operator_reads'=>false]);
        foreach (['mobile_activity_reads','mobile_dispatch_events','mobile_assignments','mobile_availability'] as $table) {
            \Illuminate\Support\Facades\Schema::drop($table);
        }
        $migration = require database_path('migrations/2026_12_31_000012_operator_read_schema.php');
        $migration->up();
        $migration->up();
        $access = app(MobileAccess::class);
        foreach (['agent','driver'] as $role) {
            $access->decide($this->admin, $this->user->id, $role, $this->input());
            $token = $this->login($role)->assertOk()->json('data.access_token');
            $headers = ['Authorization'=>'Bearer '.$token];
            $prefix = '/api/v1/mobile/'.$role.'/';
            $this->getJson($prefix.'dashboard', $headers)->assertNotFound();
            config(['mobile_release.operator_reads'=>true]);
            $this->getJson($prefix.'dashboard', $headers)->assertOk()->assertJsonPath('data.role', $role);
            $this->getJson($prefix.'assignments', $headers)->assertOk()->assertJsonCount(0, 'data.items');
            $this->getJson($prefix.'activity', $headers)->assertOk()->assertJsonCount(0, 'data.events');
            $this->getJson($prefix.'wallet', $headers)->assertOk()->assertJsonPath('data.purchasesEnabled',false);
            $other = $role === 'driver' ? 'agent' : 'driver';
            $this->getJson('/api/v1/mobile/'.$other.'/dashboard', $headers)->assertUnauthorized();
            $this->putJson($prefix.'availability', ['available'=>true,'revision'=>0], $headers)->assertNotFound();
            $this->postJson($prefix.'matching/check-in', [], $headers)->assertNotFound();
            $access->decide($this->admin, $this->user->id, $role,
                ['action'=>'revoke','version'=>$access->latest($this->user->id,$role)->id] + $this->input());
            $this->getJson($prefix.'dashboard', $headers)->assertForbidden();
            config(['mobile_release.operator_reads'=>false]);
        }
        $this->assertDatabaseCount('mobile_availability',0);
        $this->assertDatabaseCount('operator_entries',0);
    }
}
