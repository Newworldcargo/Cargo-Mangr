<?php

namespace App\Services;

use App\Models\ShipmentChargeLine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\Cargo\Entities\Shipment;

class WarehouseStorageFees
{
    public function fetch(array $payload): ?Collection
    {
        $token = config('services.wms_parcel_details_token');
        $url = config('services.wms_storage_url');
        if (!$token || !$url) return null;

        try {
            $response = Http::acceptJson()->withToken($token)->withOptions(['connect_timeout' => 2])->timeout(7)->post($url, $payload);
            $quotes = $response->json('quotes');

            return $response->successful() && is_array($quotes) ? collect($quotes)->keyBy('shipment_id') : null;
        } catch (\Illuminate\Http\Client\ConnectionException $error) {
            return null;
        }
    }

    public function forShipments(Collection $shipments): Collection
    {
        $quotes = collect();
        foreach ($shipments->pluck('id')->chunk(300) as $ids) {
            $remote = $this->fetch(['shipment_ids' => $ids->values()->all()]);
            foreach ($ids as $id) {
                $quotes->put($id, $remote === null ? ['stage' => 'unavailable']
                    : $remote->get($id, ['stage' => 'no_stock']));
            }
        }

        return $this->reconcile($shipments, $quotes);
    }

    public function payments(array $shipmentIds): Collection
    {
        return DB::table('shipment_storage_payments')->whereIn('shipment_id', $shipmentIds)
            ->selectRaw('shipment_id, stay_key, SUM(amount_minor) AS paid_minor, MAX(paid_through) AS paid_through')
            ->groupBy('shipment_id', 'stay_key')->get();
    }

    public function shipmentStates(Collection $shipments): Collection
    {
        $terminal = [Shipment::DELIVERED_STATUS, Shipment::SUPPLIED_STATUS, Shipment::RETURNED_CLIENT_GIVEN];
        $collected = $shipments->filter(fn ($shipment) => in_array((int) $shipment->status_id, $terminal, true));
        $dates = DB::table('shipment_log')->whereIn('shipment_id', $collected->pluck('id'))->whereIn('to', $terminal)
            ->where(fn ($query) => $query->whereNotIn('from', $terminal)->orWhereNull('from'))
            ->selectRaw('shipment_id, MAX(created_at) AS collected_at')->groupBy('shipment_id')->pluck('collected_at', 'shipment_id');
        (new \Illuminate\Database\Eloquent\Collection($shipments->all()))->loadMissing(['receipt', 'paymentReceipts']);
        $freight = app(WarehouseFreightPayment::class);

        return $shipments->mapWithKeys(fn (Shipment $shipment) => [$shipment->id => $freight->proof($shipment) + [
            'collected' => $collected->contains('id', $shipment->id),
            'collected_on' => $dates->has($shipment->id) ? Carbon::parse($dates->get($shipment->id))->toDateString() : null,
            'collected_at' => $dates->has($shipment->id) ? Carbon::parse($dates->get($shipment->id))->utc()->toIso8601String() : null,
        ]]);
    }

    public function reconcile(Collection $shipments, Collection $quotes): Collection
    {
        if ($shipments->isEmpty()) return collect();
        (new \Illuminate\Database\Eloquent\Collection($shipments->all()))->loadMissing('consignment:id,cargo_type,consignment_code');
        $ids = $shipments->pluck('id');
        $paid = $this->payments($ids->all())->keyBy(fn ($row) => $row->shipment_id.':'.$row->stay_key);
        $states = $this->shipmentStates($shipments);
        $legacy = ShipmentChargeLine::whereIn('shipment_id', $ids)->whereRaw('LOWER(description) LIKE ?', ['%storage%'])
            ->pluck('shipment_id')->flip();

        return $shipments->mapWithKeys(function (Shipment $shipment) use ($quotes, $paid, $legacy, $states) {
            $quote = $quotes->get($shipment->id, ['stage' => 'no_stock']);
            $state = $states->get($shipment->id);
            if (isset($quote['stay_key'])) {
                if ((int) $quote['consignment_id'] !== (int) $shipment->consignment_id
                    || strcasecmp(trim((string) $quote['tracking']), trim((string) $shipment->code)) !== 0
                    || $quote['cargo_type'] !== strtolower((string) $shipment->consignment?->cargo_type)) {
                    return [$shipment->id => ['stage' => 'review']];
                }
                $payment = $paid->get($shipment->id.':'.$quote['stay_key']);
                $quote = $this->cap($quote, $state, $payment);
                $quote['legacy_review'] = $legacy->has($shipment->id);
            } elseif ($state['collected'] && !isset($quote['closed_reason'])) {
                $quote = ['stage' => 'closed', 'closed_reason' => 'collected', 'stopped_on' => $state['collected_on']];
            }

            return [$shipment->id => $quote + ['freight_payment_status' => $state['freight_settled'] ? 'paid' : $state['status']]];
        });
    }

    private function cap(array $quote, array $state, ?object $payment): array
    {
        $collected = $state['collected'] && (empty($quote['returned_at']) || !$state['collected_at'] || $state['collected_at'] > $quote['returned_at']);
        $stops = collect([
            'collected' => collect([$quote['stopped_on'] ?? null, $collected ? $state['collected_on'] : null])->filter()->min(),
            'storage_paid' => $payment?->paid_through,
        ])->filter()->sort();
        if ($collected && !$state['collected_on'] && empty($quote['stopped_on'])) {
            $quote['stopped_on'] = null;
            $quote['closed_reason'] = 'collected';
            $quote['stage'] = 'closed';
            $quote['milestone'] = null;
            $quote['billable_days'] = 0;
            $quote['fee_minor'] = 0;
        } elseif ($stops->isNotEmpty()) {
            $quote['stopped_on'] = $stops->first();
            $quote['closed_reason'] = $stops->keys()->first();
            $quote['stage'] = 'closed';
            $quote['milestone'] = null;
            $days = (int) Carbon::parse($quote['billing_starts'])->diffInDays(Carbon::parse($quote['stopped_on']), false) + 1;
            $quote['billable_days'] = min($quote['billable_days'], max(0, $days));
            $quote['fee_minor'] = $quote['billable_days'] * $quote['rate_minor'];
        }

        $quote['paid_minor'] = (int) ($payment->paid_minor ?? 0);
        $quote['outstanding_minor'] = max(0, $quote['fee_minor'] - $quote['paid_minor']);

        return $quote;
    }
}
