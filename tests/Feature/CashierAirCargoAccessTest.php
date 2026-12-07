<?php

namespace Tests\Feature;

use App\Models\Consignment;
use App\Models\User;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\CacheManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Entities\Branch;
use Modules\Cargo\Entities\Shipment;
use Modules\Cargo\Entities\Staff;
use Modules\Cargo\Services\ShipmentOperationAccessService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class CashierAirCargoAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_testing_keeps_permissions_in_memory_even_with_a_shared_default_cache(): void
    {
        config(['cache.default' => 'file']);

        $registrar = new PermissionRegistrar(app(CacheManager::class));

        $this->assertInstanceOf(ArrayStore::class, $registrar->getCacheStore());
    }

    public function test_cashiers_have_cross_branch_shipment_and_payment_access(): void
    {
        $groupId = DB::table('permission_groups')->insertGetId(['name' => 'shipments']);
        foreach (['view-shipments', 'confirm-shipment-payment', 'edit-shipments',
            'approve-refund-requests', 'access-cross-branch-shipments',
            'view-cross-branch-shipment-details', 'collect-cross-branch-payments'] as $permission) {
            Permission::firstOrCreate(
                ['name' => $permission, 'guard_name' => 'web'],
                ['permission_group_id' => $groupId]
            );
        }
        $cashierRole = Role::create(['name' => 'Cashiers', 'guard_name' => 'web']);
        $cashierRole->givePermissionTo('view-shipments', 'confirm-shipment-payment', 'edit-shipments', 'access-cross-branch-shipments');
        $customerServiceRole = Role::create(['name' => 'Customer service', 'guard_name' => 'web']);
        $customerServiceRole->givePermissionTo('view-shipments', 'view-cross-branch-shipment-details',
            'confirm-shipment-payment', 'collect-cross-branch-payments');

        $lusaka = $this->branch('Lusaka (Head Office) Branch', 1);
        $kitwe = $this->branch('Kitwe Office', 2);
        $zimbabweOwner = $this->user('zimbabwe-owner@example.test');
        $zimbabwe = $this->branch('Zimbabwe Branch', 3, $zimbabweOwner);

        $kitweCashier = $this->user('kitwe-cashier@example.test');
        Staff::create(['code' => 1, 'user_id' => $kitweCashier->id,
            'branch_id' => $kitwe->id, 'responsible_mobile' => '000']);
        foreach ([$kitweCashier, $zimbabweOwner] as $cashier) {
            $cashier->assignRole('Cashiers');
        }

        $nonCashier = $this->user('kitwe-staff@example.test');
        Staff::create(['code' => 2, 'user_id' => $nonCashier->id,
            'branch_id' => $kitwe->id, 'responsible_mobile' => '000']);
        $nonCashier->givePermissionTo('view-shipments');
        $crossBranchViewer = $this->user('customer-service@example.test');
        Staff::create(['code' => 3, 'user_id' => $crossBranchViewer->id,
            'branch_id' => $kitwe->id, 'responsible_mobile' => '000', 'can_collect_payments' => 1]);
        $crossBranchViewer->assignRole('Customer service');

        $air = $this->shipment($lusaka, 'air', 'AIR-TEST');
        $sea = $this->shipment($lusaka, 'sea', 'SEA-TEST');
        $service = app(ShipmentOperationAccessService::class);

        $this->assertTrue($service->canView($kitweCashier, $air));
        $this->assertTrue($service->canView($zimbabweOwner, $air));
        $this->assertTrue($service->canView($kitweCashier, $sea));
        $this->assertTrue($service->canView($zimbabweOwner, $sea));
        $this->assertFalse($service->canView($nonCashier, $air));
        $this->assertTrue($service->canView($crossBranchViewer, $air));
        $this->assertFalse($service->canOperate($crossBranchViewer, $air, 'edit-shipments'));
        $this->assertTrue($service->canOperate($crossBranchViewer, $air, 'confirm-shipment-payment'));
        Staff::where('user_id', $crossBranchViewer->id)->update(['can_collect_payments' => 0]);
        $this->assertFalse($service->canOperate($crossBranchViewer, $air, 'confirm-shipment-payment'));
        $this->assertTrue($service->canOperate($kitweCashier, $air, 'confirm-shipment-payment'));
        $this->assertTrue($service->canOperate($kitweCashier, $air, 'edit-shipments'));
        $this->assertFalse($kitweCashier->can('approve-refund-requests'));
        $branchAccess = app(\Modules\Cargo\Services\BranchAccessService::class);
        $this->assertContains($lusaka->id, $branchAccess->shipmentBranchIdsFor($kitweCashier)->all());
        $this->assertNotContains($lusaka->id, $branchAccess->branchIdsFor($kitweCashier)->all());
        $this->assertNotContains($lusaka->id, $branchAccess->shipmentBranchIdsFor($crossBranchViewer)->all());
    }

    private function user(string $email): User
    {
        return User::create(['name' => $email, 'email' => $email,
            'password' => bcrypt('password'), 'role' => User::STAFF, 'verified' => true]);
    }

    private function branch(string $name, int $code, ?User $owner = null): Branch
    {
        $owner ??= $this->user('owner-' . $code . '@example.test');
        return Branch::create(['code' => $code, 'user_id' => $owner->id,
            'name' => $name, 'email' => 'branch-' . $code . '@example.test']);
    }

    private function shipment(Branch $branch, string $mode, string $code): Shipment
    {
        $consignment = Consignment::create(['consignment_code' => $code,
            'name' => $code, 'cargo_type' => $mode]);
        $shipment = Shipment::create(['code' => $code, 'branch_id' => $branch->id,
            'status_id' => Shipment::SAVED_STATUS, 'type' => Shipment::DROPOFF,
            'shipping_date' => now()->toDateString()]);
        $shipment->setRelation('consignment', $consignment);
        return $shipment;
    }
}
