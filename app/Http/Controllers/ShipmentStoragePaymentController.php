<?php

namespace App\Http\Controllers;

use App\Services\AuditLogService;
use App\Services\WarehouseStorageFees;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Cargo\Entities\Shipment;
use Modules\Cargo\Services\ShipmentOperationAccessService;

class ShipmentStoragePaymentController extends Controller
{
    public function store(Request $request, Shipment $shipment, WarehouseStorageFees $fees, ShipmentOperationAccessService $access, AuditLogService $audit)
    {
        abort_unless($access->canOperate($request->user(), $shipment, 'confirm-shipment-payment'), 403);
        $data = $request->validateWithBag('storagePayment', [
            'stay_key' => ['required', 'size:64'],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'quote_date' => ['required', 'date_format:Y-m-d'],
            'method' => ['required', 'in:cash,card,bank_transfer,mobile_money'],
            'payment_reference' => ['required', 'string', 'max:100'],
        ]);

        $receipt = DB::transaction(function () use ($data, $fees, $audit, $request, $shipment) {
            $shipment = Shipment::whereKey($shipment->id)->lockForUpdate()->firstOrFail();
            $quote = $fees->forShipments(collect([$shipment]))->get($shipment->id);
            if (($quote['stay_key'] ?? null) !== $data['stay_key'] || ($quote['as_of'] ?? null) !== $data['quote_date']
                || ($quote['outstanding_minor'] ?? 0) !== (int) $data['amount_minor'] || !empty($quote['legacy_review'])) {
                throw ValidationException::withMessages([
                    'amount_minor' => 'The storage balance changed or could not be verified. Reload the shipment and review the current charge.',
                ])->errorBag('storagePayment');
            }

            $receipt = 'STG-'.Str::upper(Str::random(16));
            DB::table('shipment_storage_payments')->insert([
                'shipment_id' => $shipment->id, 'user_id' => $request->user()->id,
                'stay_key' => $quote['stay_key'], 'paid_through' => $quote['as_of'],
                'amount_minor' => $quote['outstanding_minor'], 'assessed_minor' => $quote['fee_minor'],
                'method' => $data['method'], 'payment_reference' => $data['payment_reference'],
                'receipt_number' => $receipt, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $audit->createLog('storage_payment_recorded', $shipment, null, [], [
                'receipt_number' => $receipt, 'amount_minor' => $quote['outstanding_minor'], 'currency' => 'ZMW',
                'paid_through' => $quote['as_of'], 'method' => $data['method'], 'reference' => $data['payment_reference'],
            ]);

            return $receipt;
        }, 3);

        return back()->with('success', 'Storage payment recorded. Receipt '.$receipt.'.');
    }
}
