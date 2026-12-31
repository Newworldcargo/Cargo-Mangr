<?php

namespace App\Services;

use App\Models\OutboundMessage;
use App\Services\Messaging\Outbox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Entities\Shipment;

class StorageReminders
{
    public function __construct(private WarehouseStorageFees $fees, private Outbox $outbox)
    {
    }

    public function run(bool $dryRun): ?array
    {
        $raw = $this->fees->fetch(['reminders' => true]);
        if ($raw === null) return null;

        $shipments = Shipment::with(['client', 'consignment'])->whereKey($raw->keys()->all())->get();
        $quotes = $this->fees->reconcile($shipments, $raw);
        $candidates = 0;
        $queued = 0;
        foreach ($shipments as $shipment) {
            $quote = $quotes->get($shipment->id);
            $email = $this->email($shipment);
            if (!$email || !$this->eligible($quote)) continue;
            $candidates++;
            if ($dryRun) continue;

            $queued += (int) DB::transaction(function () use ($shipment, $quote, $email) {
                Shipment::whereKey($shipment->id)->lockForUpdate()->firstOrFail();
                $key = ['shipment_id' => $shipment->id, 'stay_key' => $quote['stay_key'], 'milestone' => $quote['milestone']];
                if (DB::table('shipment_storage_reminders')->where($key)->exists()) return false;
                $message = $this->outbox->enqueue(
                    'email', 'storage_reminder', $email,
                    $this->content($shipment, $quote) + $key,
                    'storage:'.$quote['stay_key'].':'.$quote['milestone'],
                    now()->endOfDay()
                );
                if (!$message) return false;

                DB::table('shipment_storage_reminders')->insert($key + ['outbound_message_id' => $message->id, 'created_at' => now()]);

                return true;
            }, 3);
        }

        return ['eligible' => $candidates, 'queued' => $queued];
    }

    public function canDeliver(OutboundMessage $message): ?bool
    {
        $data = $message->content;
        $shipment = Shipment::with(['client', 'consignment'])->find($data['shipment_id'] ?? null);
        if (!$shipment || $this->email($shipment) !== $message->recipient) return false;

        $quote = $this->fees->forShipments(collect([$shipment]))->get($shipment->id);
        if (($quote['stage'] ?? null) === 'unavailable') return null;

        return $this->eligible($quote) && $quote['stay_key'] === $data['stay_key'] && $quote['milestone'] === $data['milestone']
            && $this->content($shipment, $quote)['body'] === $data['body'];
    }

    private function eligible(?array $quote): bool
    {
        return !empty($quote['milestone']) && empty($quote['legacy_review'])
            && ($quote['milestone'] === 'upcoming' || $quote['outstanding_minor'] > 0);
    }

    private function email(Shipment $shipment): ?string
    {
        $email = strtolower(trim((string) $shipment->client?->email));
        if ($shipment->contact_pending || !$shipment->client || $shipment->client->is_archived
            || !filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/(?:\.invalid|\.test|@example\.com)$/i', $email)) return null;

        return $email;
    }

    private function content(Shipment $shipment, array $quote): array
    {
        $name = $shipment->client?->name ?: $shipment->reciver_name;
        $code = $shipment->code;
        $consignment = $shipment->consignment->consignment_code;
        $start = Carbon::parse($quote['billing_starts'])->format('d F Y');
        $due = Carbon::parse($quote['due_on'])->format('d F Y');
        $location = $quote['cargo_type'] === 'air' ? 'Carousel Mall, Shop 62A' : 'Makeni Warehouse';
        $cargo = $quote['cargo_type'] === 'air' ? 'Air Cargo' : 'Sea Cargo';
        $amount = 'K'.number_format($quote['outstanding_minor'] / 100, 2);
        $notice = match ($quote['milestone']) {
            'upcoming' => "Please note that your parcel under {$code}, consignment {$consignment}, will start accumulating storage charges on {$start}.",
            'started' => "Your parcel under {$code}, consignment {$consignment}, started accumulating storage charges on {$start}. Your current balance is {$amount}.",
            'due' => "Storage charges for your parcel under {$code}, consignment {$consignment}, are due on {$due}. Your current balance is {$amount}. Billing started on {$start}.",
        };

        return [
            'subject' => 'Storage reminder for parcel '.$code,
            'body' => "Dear Esteemed Client,\n\nCustomer: {$name}\n{$notice}\n"
                ."Kindly pass through our offices at {$location} for {$cargo} payment and collection of your parcel.\n\n"
                ."Uncollected Air Cargo parcels attract K20/day after 14 days. Uncollected Sea Cargo parcels attract K100/day after 30 days. "
                ."Storage fees continue to accrue until the parcel is collected or its storage charges are fully paid.\n\nWe value your support.\n\nRegards,\nNew World Cargo\nShipping Made Easy",
        ];
    }
}
