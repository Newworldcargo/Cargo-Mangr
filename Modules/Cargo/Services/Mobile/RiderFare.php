<?php

namespace Modules\Cargo\Services\Mobile;

use App\Models\{NwcReceipt, ShipmentPaymentReceipt, Transxn};
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Entities\{Shipment, ShipmentSetting};
use Modules\CustomerPortalApi\Services\PaymentAttemptGuard;

/** Frozen invoice terms. All writes serialize on the same shipment as the payment provider. */
final class RiderFare
{
    public const METHODS = ['cash_payment','airtel','mtn','zamtel'];

    public static function canConfigure(): bool
    {
        return app()->environment('staging')
            && app(\Modules\Cargo\Services\BranchAccessService::class)->isTopAdmin(auth()->user())
            && !app(\Modules\Users\Services\ImpersonationService::class)->isActive();
    }

    public static function policy(): string
    {
        return ShipmentSetting::getVal('local_rider_payment') ?? config('nwc_matching.rider_payment','prepaid');
    }

    public static function rate(): int
    {
        return (int) (ShipmentSetting::getVal('local_rider_rate_bps') ?? 2000);
    }

    public static function issue(Shipment $s, Transxn $bill, int $minor): void
    {
        if (!app()->environment('staging')) return;
        $mode = self::policy();
        if (!in_array($mode,['arrival','app_arrival'],true)) return;
        $grams = DeliveryMatching::defaultLoad($s);
        if (!$grams || !DeliveryMatching::riderTrip($s,$grams)) return;
        $rate = self::rate();
        abort_unless($rate >= 0 && $rate <= 10000,409);
        DB::table('local_rider_fares')->insert([
            'shipment_id'=>$s->id,'invoice_id'=>$bill->id,'amount_minor'=>$minor,
            'rate_bps'=>$rate,'share_minor'=>intdiv($minor*$rate+5000,10000),
            'allow_direct'=>$mode === 'arrival','created_at'=>now(),'updated_at'=>now(),
        ]);
    }

    public static function find(int $shipment): ?object
    {
        if (!app()->environment('staging')) return null;
        return DB::table('local_rider_fares')->where('shipment_id',$shipment)
            ->when(DB::transactionLevel(),fn ($q) => $q->lockForUpdate())->first();
    }

    public static function pending(Shipment $s): bool
    {
        if ($s->paid || $s->booking_source !== 'online_booking' || $s->captain_id) return false;
        $fare = self::find($s->id);
        if (!$fare || $fare->settled_at) return false;
        $booking = LocalDeliveryBill::booking($s,true);
        $bill = Transxn::where('shipment_id',$s->id)->where('status','!=','voided_duplicate')
            ->when(DB::transactionLevel(),fn ($q) => $q->lockForUpdate())->get();
        if (!$booking || $bill->count() !== 1) return false;
        $bill = $bill->first();
        $details = $bill->online_payment_details;
        $amount = (int) $fare->amount_minor;
        return $amount > 0 && $booking->status === 'accepted' && $booking->client_id == $s->client_id
            && $booking->branch_id == $s->branch_id && $booking->reference === $s->order_id
            && $booking->currency === 'ZMW' && LocalDeliveryBill::portalDraft($s,$booking,true)
            && $bill->id == $fare->invoice_id && $bill->status === 'pending' && $bill->currency === 'ZMW'
            && $bill->collection_branch_id == $s->branch_id && PaymentAttemptGuard::minorUnits($bill->refunded_amount ?? 0) === 0
            && ($details['source'] ?? null) === 'local-delivery' && ($details['booking_id'] ?? null) == $booking->id
            && ($details['base_minor'] ?? null) === $amount && ($details['charges'] ?? null) === []
            && PaymentAttemptGuard::minorUnits($bill->total) === $amount
            && PaymentAttemptGuard::minorUnits($booking->quoted_amount) === $amount
            && in_array(PaymentAttemptGuard::minorUnits($s->amount_to_be_collected),[0,$amount],true)
            && !ShipmentPaymentReceipt::where('shipment_id',$s->id)
                ->when(DB::transactionLevel(),fn ($q) => $q->lockForUpdate())->first()
            && !app(PaymentAttemptGuard::class)->unresolved($s->id, DB::transactionLevel() > 0);
    }

    public static function bind(object $job, OperatorWallet $wallet): void
    {
        if (!Dispatch::direct($job) || !self::find($job->shipment_id)) return;
        $external = ($wallet->rules['engagement'] ?? null) === 'external';
        abort_unless(DB::table('local_rider_fares')->where('shipment_id',$job->shipment_id)
            ->whereNull('assignment_id')->update(['assignment_id'=>$job->id,'rider_id'=>$wallet->user,
                'external'=>$external,'updated_at'=>now()]),409);
    }

    public static function report(object $job, Shipment $s, array $collection): void
    {
        $fare = self::find($s->id);
        abort_unless(Dispatch::direct($job) && $fare && $fare->assignment_id == $job->id
            && $fare->external && $fare->allow_direct && !$s->paid && self::pending($s)
            && !app(PaymentAttemptGuard::class)->blocksCash($s->id)
            && self::matches($fare,$collection),409,'Refresh payment details before collecting.');
        if ($fare->method) return;
        DB::table('local_rider_fares')->where('shipment_id',$s->id)->update([
            'method'=>$collection['method'],'reported_at'=>now(),'updated_at'=>now(),
        ]);
    }

    private static function matches(object $fare, array $collection): bool
    {
        $method = $collection['method'] ?? null;
        return in_array($method,self::METHODS,true) && (!$fare->method || $fare->method === $method)
            && ($collection['amountMinor'] ?? null) === (int) $fare->amount_minor;
    }

    public static function payments(array $assignments): array
    {
        if (!$assignments || !app()->environment('staging')) return [];
        $out = [];
        foreach (DB::table('local_rider_fares as f')->join('shipments as s','s.id','=','f.shipment_id')
            ->whereIn('f.assignment_id',$assignments)->get(['f.*','s.paid']) as $row) {
            $out[$row->assignment_id] = [
                'invoiceId'=>(int)$row->invoice_id,'currency'=>'ZMW','amountMinor'=>(int)$row->amount_minor,
                'status'=>$row->paid ? 'paid' : ($row->reported_at ? 'confirm_collection' : 'due'),
                'method'=>$row->method,'riderMethods'=>!$row->paid && $row->external && $row->allow_direct
                    && !$row->reported_at && !app(PaymentAttemptGuard::class)->blocksCash($row->shipment_id)
                    ? self::METHODS : [],
            ];
        }
        return $out;
    }

    public static function replay(object $job, ?array $collection): void
    {
        $fare = Dispatch::direct($job) ? self::find($job->shipment_id) : null;
        if ($fare && $fare->reported_at) {
            abort_unless($collection && self::matches($fare,$collection),409);
        } else {
            abort_if($collection !== null,409);
        }
    }

    public static function settle(object $job, Shipment $s, ?array $collection): void
    {
        $fare = Dispatch::direct($job) ? self::find($s->id) : null;
        if (!$fare) {
            abort_if($collection !== null,409);
            return;
        }
        abort_unless($fare->assignment_id == $job->id && !$fare->settled_at,409);
        if ($fare->method) {
            abort_unless($collection && $fare->external && $fare->allow_direct
                && self::matches($fare,$collection) && self::pending($s),409,'Confirm the exact payment made to the rider.');
            abort_if(NwcReceipt::where('shipment_id',$s->id)->lockForUpdate()->first(),409);
            $bill = Transxn::lockForUpdate()->findOrFail($fare->invoice_id);
            $receipt = ShipmentPaymentReceipt::create([
                'shipment_id'=>$s->id,'collection_branch_id'=>$s->branch_id,'user_id'=>$fare->rider_id,
                'method_of_payment'=>$fare->method,'amount'=>$fare->amount_minor/100,'currency'=>'ZMW',
                'status'=>'active','refunded'=>false,'cashier_name'=>'Direct rider','receipt_number'=>$bill->receipt_number,
            ]);
            NwcReceipt::create(['shipment_id'=>$s->id,'receipt_number'=>$bill->receipt_number,
                'payment_currency'=>'ZMW','bill_kwacha'=>$bill->total,'method_of_payment'=>$fare->method,
                'user_id'=>$fare->rider_id,'cashier_name'=>'Direct rider','collection_branch_id'=>$s->branch_id]);
            $bill->status = 'completed';
            $bill->saveOrFail();
            $s->paid = 1;
        } else {
            abort_unless($collection === null && LocalDeliveryBill::cleared($s),409,'Payment is still required.');
            $receipt = ShipmentPaymentReceipt::where('shipment_id',$s->id)->where('refunded',false)
                ->whereIn('status',['active','completed'])->sole();
        }
        if ($fare->external) {
            $work = DB::table('operator_work_terms')->where('assignment_id',$job->id)->where('role','agent')
                ->where('user_id',$fare->rider_id)->lockForUpdate()->sole();
            abort_unless($work->basis_minor == $fare->amount_minor && (!$fare->method || $work->fee_minor == $fare->share_minor),409);
            // Settle exactly one leg. The original fare and rate remain in the audit row.
            DB::table('operator_work_terms')->where('id',$work->id)->update([
                'fee_minor'=>$fare->method ? $fare->share_minor : 0,
                'commission_minor'=>$fare->method ? 0 : $fare->amount_minor-$fare->share_minor,
            ]);
        }
        DB::table('local_rider_fares')->where('shipment_id',$s->id)->update([
            'receipt_id'=>$receipt->id,'method'=>$fare->method ?: 'app','settled_at'=>now(),'updated_at'=>now(),
        ]);
    }
}
