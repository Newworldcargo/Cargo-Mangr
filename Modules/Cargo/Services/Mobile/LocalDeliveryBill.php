<?php

namespace Modules\Cargo\Services\Mobile;

use App\Models\{Transxn, User, ShipmentPaymentReceipt, NwcReceipt, ShipmentChargeLine};
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Cargo\Entities\{OnlineBookingRequest, Shipment, ShipmentDispatchEntry};
use Modules\Cargo\Services\{ShipmentDispatchService, ShipmentOperationAccessService};
use Modules\CustomerPortalApi\Models\{PortalPaymentIntent, PortalShipmentDraft};
use Modules\CustomerPortalApi\Services\PaymentAttemptGuard;
use Modules\CustomerPortalApi\Services\StagingCollection;
use Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant;
use Modules\Users\Services\ImpersonationService;

final class LocalDeliveryBill
{
    private static function current($query)
    {
        // A consistent snapshot may predate the shipment lock on MariaDB.
        // Financial decisions inside a transaction must read current rows.
        return DB::transactionLevel() > 0 ? $query->lockForUpdate() : $query;
    }

    public static function booking(Shipment $shipment, bool $lock = false): ?OnlineBookingRequest
    {
        if ($shipment->booking_source !== 'online_booking') return null;
        return OnlineBookingRequest::where('shipment_id',$shipment->id)->where('service','local')
            ->when($lock && DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first();
    }

    public static function portalDraft(Shipment $shipment, OnlineBookingRequest $booking, bool $lock = false): ?PortalShipmentDraft
    {
        return PortalShipmentDraft::where('online_booking_id',$booking->id)->where('client_id',$shipment->client_id)
            ->where('shipment_id',$shipment->id)->where('status','submitted')
            ->when($lock && DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first();
    }

    public static function canIssue(User $actor, Shipment $shipment): bool
    {
        return StagingDeviceGrant::enabled() && !app(ImpersonationService::class)->isActive()
            && app(ShipmentDispatchService::class)->canManage($actor,$shipment)
            && app(ShipmentOperationAccessService::class)->canOperate($actor,$shipment,'confirm-shipment-payment');
    }

    public static function issue(User $actor, int $id, int $minor): void
    {
        DB::transaction(function () use ($actor,$id,$minor) {
            $s = Shipment::lockForUpdate()->findOrFail($id);
            abort_unless(self::canIssue($actor,$s),403);
            $booking = self::booking($s, true);
            $draft = $booking ? self::portalDraft($s,$booking,true) : null;
            abort_unless($booking && $draft && $booking->status === 'accepted' && $booking->branch_id == $s->branch_id
                && $booking->client_id == $s->client_id && $booking->currency === 'ZMW' && $minor > 0
                && !$s->mission_id && !$s->consignment_id && !$s->is_flagged && !$s->paid
                && app(ShipmentDispatchService::class)->eligible($s) && $s->status_id != Shipment::RECIVED_STATUS
                && ShipmentDispatchEntry::where('shipment_id',$id)->exists(),409);
            $quote = PaymentAttemptGuard::minorUnits($booking->quoted_amount);
            if ($quote === null || ($quote && $minor !== $quote) || (!$quote && $draft->quote_id)
                || PaymentAttemptGuard::minorUnits($s->amount_to_be_collected) !== $quote
                || PaymentAttemptGuard::minorUnits($s->shipping_cost) !== $quote) {
                throw ValidationException::withMessages(['price'=>'Check the current booking and shipment charges before billing.']);
            }
            foreach ([Transxn::class,ShipmentPaymentReceipt::class,NwcReceipt::class,ShipmentChargeLine::class] as $model) {
                if ($model::where('shipment_id',$id)->exists()) {
                    throw ValidationException::withMessages(['price'=>'This shipment already has billing activity. Review it in Finance.']);
                }
            }
            abort_if(DB::table('mobile_assignments')->where('shipment_id',$id)->exists(),409);
            app(PaymentAttemptGuard::class)->assertNoUnresolvedPayment($id);
            // A manual price is recorded only for an unpriced draft. Keep shipment collection fields unchanged.
            if (!$quote) $booking->update(['quoted_amount'=>$minor / 100]);
            $bill = Transxn::create(['shipment_id'=>$id,'collection_branch_id'=>$s->branch_id,
                'receipt_number'=>'REC-LOCAL-'.Str::upper(Str::random(16)),'currency'=>'ZMW',
                'total'=>$minor / 100,'status'=>'pending','discount_value'=>0]);
            $bill->online_payment_details = ['source'=>'local-delivery','base_minor'=>$minor,'charges'=>[],
                'booking_id'=>$booking->id,'original_quote_minor'=>$quote];
            $bill->saveOrFail();
            RiderFare::issue($s,$bill,$minor);
            app(AuditLogService::class)->createLog('local_delivery_invoice',$bill,null,[],
                ['shipment_id'=>$id,'booking_id'=>$booking->id,'amount_minor'=>$minor,'actor_id'=>$actor->id],
                'Local ZMW invoice issued for customer payment.');
        },3);
    }

    /** Called under the shipment lock before offering work or advancing custody. */
    public static function cleared(Shipment $s): bool
    {
        $booking = self::booking($s, true);
        // An orphaned or non-local online booking cannot fall through to the
        // zero-collection legacy path. Existing non-online staff shipments remain supported.
        if (!$booking) return $s->booking_source !== 'online_booking'
            && PaymentAttemptGuard::minorUnits($s->amount_to_be_collected) === 0
            && !self::current(OnlineBookingRequest::where('shipment_id',$s->id))->first();
        $bills = self::current(Transxn::where('shipment_id',$s->id)->where('status','!=','voided_duplicate')
            ->latest('id')->limit(2))->get();
        if ($bills->count() !== 1) return false;
        $bill = $bills->first();
        $minor = PaymentAttemptGuard::minorUnits($booking->quoted_amount);
        $details = $bill?->online_payment_details;
        if (!$s->paid || !$minor || $booking->currency !== 'ZMW' || $booking->status !== 'accepted'
            || $booking->client_id != $s->client_id || $booking->branch_id != $s->branch_id || $booking->reference !== $s->order_id
            || !self::portalDraft($s, $booking, true)
            || !$bill || $bill->status !== 'completed' || $bill->currency !== 'ZMW'
            || $bill->collection_branch_id != $s->branch_id
            || PaymentAttemptGuard::minorUnits($bill->refunded_amount ?? 0) !== 0
            || !is_array($details) || ($details['source'] ?? null) !== 'local-delivery'
            || ($details['booking_id'] ?? null) != $booking->id
            || ($details['base_minor'] ?? null) !== $minor || ($details['charges'] ?? null) !== []
            || PaymentAttemptGuard::minorUnits($bill->total) !== $minor
            || !in_array(PaymentAttemptGuard::minorUnits($s->amount_to_be_collected),[0,$minor],true)
            || app(PaymentAttemptGuard::class)->unresolved($s->id, DB::transactionLevel() > 0)) return false;
        // More than one active receipt is a reconciliation exception, not clearance.
        if (self::current(ShipmentPaymentReceipt::where('shipment_id', $s->id)->where('refunded', false)
            ->whereIn('status', ['active', 'completed'])->limit(2))->get(['id'])->count() !== 1) return false;
        return self::current(PortalPaymentIntent::from('customer_portal_payment_intents as p')
            ->join('shipment_payment_receipts as r','r.id','=','p.receipt_id')
            ->where('p.invoice_id',$bill->id)->where('p.client_id',$s->client_id)->where('p.shipment_id',$s->id)
            ->whereNull('p.initiated_by')->where(function ($query) {
                $query->where('p.provider_environment','https://api.lipila.dev');
                if (StagingCollection::active()) {
                    $query->orWhere(function ($live) {
                        $live->where('p.provider_environment', StagingCollection::LIVE)
                            ->whereIn('p.intent_id', function ($references) {
                                $references->select('reference')->from('staging_live_collections')->where('role', 'customer');
                            });
                    });
                }
            })
            ->where('p.provider','lipila')->where('p.method','mobile-money')->where('p.status','succeeded')
            ->where('p.currency','ZMW')->where('p.amount_minor',$minor)->where('r.shipment_id',$s->id)
            ->where('r.currency','ZMW')->where('r.amount',$minor / 100)->where('r.refunded',false)
            ->where('r.collection_branch_id', $s->branch_id)->where('r.method_of_payment', 'Lipila mobile money')
            ->whereNull('r.user_id')->whereIn('r.status',['active','completed'])->limit(2))->get(['p.id'])->count() === 1;
    }
}
