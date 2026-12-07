<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportsNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_open_report_directory(): void
    {
        $this->get(route('reports.index'))->assertRedirect();
    }

    public function test_staff_without_report_permission_is_denied(): void
    {
        $this->actingAs(User::create(['name' => 'Reports Test', 'email' => 'reports@example.test', 'password' => bcrypt('test'), 'role' => User::STAFF]));
        $this->get(route('reports.index'))->assertForbidden();
    }

    public function test_authorized_staff_can_open_directory_and_existing_report_link(): void
    {
        $user = User::create(['name' => 'Reports Test', 'email' => 'reports@example.test', 'password' => bcrypt('test'), 'role' => User::STAFF]);
        \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'view-nwc-reports', 'guard_name' => 'web'], [
            'permission_group_id' => \Illuminate\Support\Facades\DB::table('permission_groups')->value('id'),
        ]);
        $user->givePermissionTo('view-nwc-reports');
        $this->actingAs($user);
        \Illuminate\Support\Facades\DB::table('currencies')->where('code', 'USD')->update(['default' => 1]);
        $this->get(route('reports.index'))->assertOk()->assertSee('Transactions Report')->assertSee(route('reports.nwc.index'), false)->assertDontSee('NWC Reports');
        $this->assertContains('permission:view-nwc-reports', app('router')->getRoutes()->getByName('reports.nwc.index')->gatherMiddleware());
    }

    public function test_top_admin_sees_transactions_without_a_separate_permission(): void
    {
        $user = User::create(['name' => 'Reports Admin', 'email' => 'reports-admin@example.test', 'password' => bcrypt('test'), 'role' => User::ADMIN]);
        $this->actingAs($user);
        \Illuminate\Support\Facades\DB::table('currencies')->where('code', 'USD')->update(['default' => 1]);
        $this->get(route('reports.index'))->assertOk()->assertSee('Transactions Report')->assertSee(route('reports.nwc.index'), false);
        $this->assertTrue($user->can('view-nwc-reports'));
        $request = \Illuminate\Http\Request::create('/reports/nwc');
        $response = app(\Spatie\Permission\Middlewares\PermissionMiddleware::class)->handle($request, fn () => response('allowed'), 'view-nwc-reports');
        $this->assertSame('allowed', $response->getContent());
        $this->assertFalse($user->can('export-nwc-reports'));
    }

    public function test_storage_only_staff_does_not_gain_transactions_access(): void
    {
        $user = User::create(['name' => 'Storage Staff', 'email' => 'storage-staff@example.test', 'password' => bcrypt('test'), 'role' => User::STAFF]);
        \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'view-storage-fees-reports', 'guard_name' => 'web'], [
            'permission_group_id' => \Illuminate\Support\Facades\DB::table('permission_groups')->value('id'),
        ]);
        $user->givePermissionTo('view-storage-fees-reports');
        $this->actingAs($user);
        \Illuminate\Support\Facades\DB::table('currencies')->where('code', 'USD')->update(['default' => 1]);
        $this->get(route('reports.index'))->assertOk()->assertSee('Monthly Storage Fees')->assertDontSee('Transactions Report');
        $this->get(route('reports.nwc.index'))->assertForbidden();
    }
}
