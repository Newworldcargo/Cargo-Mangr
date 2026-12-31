<?php

namespace Tests\Feature;

use App\Models\Consignment;
use App\Services\WarehouseStorageFees;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class WarehouseReleaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_routes_stay_authenticated_and_schema_is_present(): void
    {
        foreach ([
            'shipments.storage-payment.store' => 'POST',
            'consignments.warehouse-status-feed' => 'GET',
            'consignments.pending-parcels' => 'GET',
            'consignments.pending-parcels.store' => 'POST',
            'consignments.pending-parcels.contact' => 'POST',
            'consignment.import.pending-contacts' => 'POST',
        ] as $name => $method) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertContains($method, $route->methods());
            $this->assertContains('auth', $route->gatherMiddleware());
        }
        $this->assertTrue(Gate::has('edit-consignment-details'));
        foreach (['shipment_storage_payments', 'shipment_storage_reminders', 'consignment_pending_parcel_access'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        $this->assertTrue(Schema::hasColumns('shipments', [
            'contact_pending', 'warehouse_mark', 'warehouse_received_at', 'warehouse_received_id',
            'warehouse_received_name', 'warehouse_received_code',
        ]));
    }

    public function test_warehouse_endpoints_require_their_own_credential_and_validate_input(): void
    {
        $batch = Consignment::create(['name'=>'Inbound', 'consignment_code'=>'TEST-WMS', 'cargo_type'=>'sea']);
        config(['services.wms_parcel_details_token'=>'warehouse-test']);
        foreach (['payment-verification', 'storage-payments', "consignments/{$batch->id}/receipts"] as $path) {
            $url = '/api/warehouse/'.$path;
            $this->withToken('unrelated-device')->postJson($url, [])->assertForbidden();
            $this->withToken('warehouse-test')->postJson($url, [])->assertUnprocessable();
        }
        config(['services.wms_parcel_details_token'=>null]);
        $this->postJson('/api/warehouse/payment-verification', [])->assertForbidden();
    }

    public function test_storage_outage_does_not_present_a_free_quote(): void
    {
        config(['services.wms_storage_url'=>'https://warehouse.test/quotes',
            'services.wms_parcel_details_token'=>'test-only']);
        Http::fake(['warehouse.test/*'=>Http::response([], 503)]);
        $shipment = new \Modules\Cargo\Entities\Shipment;
        $shipment->id = 41;
        $result = app(WarehouseStorageFees::class)->forShipments(collect([$shipment]));
        $this->assertSame('unavailable', $result->get(41)['stage']);
        $this->assertArrayNotHasKey('outstanding_minor', $result->get(41));
        Http::assertSentCount(1);
    }
}
