<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Consignment;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class WarehouseReceiptController extends Controller
{
    public function store(Request $request, Consignment $consignment)
    {
        $token = config('services.wms_parcel_details_token');
        abort_unless(is_string($token) && $token !== '' && hash_equals($token, (string) $request->bearerToken()), 403);

        $data = $request->validate([
            'receipts' => ['required', 'array', 'min:1', 'max:200'],
            'receipts.*.shipment_id' => ['required', 'integer', 'distinct', 'min:1'],
            'receipts.*.received_at' => ['required', 'date', 'before_or_equal:' . now()->addMinutes(5)->toIso8601String()],
            'receipts.*.warehouse_id' => ['required_with:receipts.*.warehouse_name', 'nullable', 'integer', 'min:1'],
            'receipts.*.warehouse_name' => ['required_with:receipts.*.warehouse_id', 'nullable', 'string', 'max:190'],
            'receipts.*.warehouse_code' => ['nullable', 'string', 'max:50'],
        ]);
        $byId = collect($data['receipts'])->keyBy('shipment_id');

        return DB::transaction(function () use ($consignment, $byId) {
            $locked = Consignment::whereKey($consignment->id)->lockForUpdate()->firstOrFail();
            $shipments = $locked->shipments()->whereKey($byId->keys())->orderBy('id')->lockForUpdate()->get([
                'id', 'warehouse_received_at', 'warehouse_received_id', 'warehouse_received_name', 'warehouse_received_code',
            ]);
            $changed = false;

            $locations = [];
            foreach ($shipments as $shipment) {
                $receipt = $byId[$shipment->id];
                if ($shipment->warehouse_received_at === null) {
                    $shipment->warehouse_received_at = Carbon::parse($receipt['received_at'])->setTimezone(config('app.timezone'))->toDateTimeString();
                }
                if ($shipment->warehouse_received_id === null && !empty($receipt['warehouse_id']) && !empty($receipt['warehouse_name'])) {
                    $shipment->warehouse_received_id = $receipt['warehouse_id'];
                    $shipment->warehouse_received_name = $receipt['warehouse_name'];
                    $shipment->warehouse_received_code = $receipt['warehouse_code'] ?? null;
                }
                if ($shipment->isDirty()) {
                    $shipment->save();
                    $changed = true;
                }
                if (!empty($receipt['warehouse_id']) && (int) $shipment->warehouse_received_id === (int) $receipt['warehouse_id']) {
                    $locations[] = $shipment->id;
                }
            }

            if ($changed) {
                $locked->touch();
            }

            return response()->json(['received_ids' => $shipments->modelKeys(), 'warehouse_ids_acknowledged' => $locations]);
        }, 3);
    }
}
