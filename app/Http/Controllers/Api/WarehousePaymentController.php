<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Cargo\Entities\Shipment;

class WarehousePaymentController extends Controller
{
    public function storagePayments(Request $request): JsonResponse
    {
        $token = config('services.wms_parcel_details_token');
        abort_unless(is_string($token) && $token !== '' && hash_equals($token, (string) $request->bearerToken()), 403);

        $data = $request->validate([
            'shipment_ids' => ['required', 'array', 'min:1', 'max:100'],
            'shipment_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
        ]);
        $shipments = Shipment::with(['receipt', 'paymentReceipts'])->whereKey($data['shipment_ids'])->get();
        $fees = app(\App\Services\WarehouseStorageFees::class);

        return response()->json([
            'payments' => $fees->payments($shipments->modelKeys())->values(),
            'shipments' => $fees->shipmentStates($shipments)->values(),
            'freight_stops_storage' => false,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function verify(Request $request): JsonResponse
    {
        $token = config('services.wms_parcel_details_token');
        abort_unless(is_string($token) && $token !== '' && hash_equals($token, (string) $request->bearerToken()), 403);

        $data = $request->validate([
            'shipment_ids' => ['required', 'array', 'min:1', 'max:100'],
            'shipment_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
        ]);

        $shipments = Shipment::with(['receipt', 'paymentReceipts'])->whereKey($data['shipment_ids'])->get()
            ->map(function (Shipment $shipment) {
                return app(\App\Services\WarehouseFreightPayment::class)->proof($shipment);
            });

        return response()->json(['shipments' => $shipments])->header('Cache-Control', 'private, no-store');
    }
}
