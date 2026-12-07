<?php

namespace Modules\Reports\Services;

class ReportCatalogue
{
    public static function all(): array
    {
        return [
            'customer-care' => ['title' => 'Monthly Customer Care', 'category' => 'Customer Care', 'icon' => 'headset', 'description' => 'Client contacts, reminders and case resolution.', 'kinds' => ['contact', 'case', 'arrival']],
            'copperbelt-deliveries' => ['title' => 'Copperbelt Deliveries', 'category' => 'Dispatch', 'icon' => 'truck', 'description' => 'Completed deliveries, trips and driver activity.', 'kinds' => ['delivery', 'trip']],
            'storage-fees' => ['title' => 'Monthly Storage Fees', 'category' => 'Sales', 'icon' => 'warehouse', 'description' => 'Recorded storage bills, receipts and approved waivers by currency.', 'kinds' => ['storage']],
        ];
    }

    public static function get(string $report): array
    {
        abort_unless(isset(self::all()[$report]), 404);
        return self::all()[$report];
    }

    public static function fields(string $kind): array
    {
        $mode = ['cargo_mode' => ['Cargo mode', 'select', ['Air', 'Sea']]];
        $client = ['client_id' => ['Customer', 'customer']];
        $officer = ['officer_id' => ['Officer / owner', 'officer']];
        $consignment = ['consignment_ref' => ['Consignment reference', 'text']];
        $destination = ['destination' => ['Destination', 'text']];
        $market = ['market' => ['Client market', 'select', ['Zambia', 'Zimbabwe']]];
        $note = ['notes' => ['Notes / next action', 'textarea']];
        return match ($kind) {
            'contact' => ['event_date' => ['Contact date', 'date'], 'reference' => ['Contact reference', 'text']] + $client + $officer + $market + $mode + $consignment + [
                'entry_type' => ['Contact type', 'select', ['Contact', 'Reminder']],
                'channel' => ['Channel', 'select', ['Phone', 'WhatsApp', 'Email', 'In person']],
                'target_date' => ['Next action date', 'date'],
            ] + $note,
            'case' => ['event_date' => ['Opened date', 'date'], 'reference' => ['Case reference', 'text']] + $client + $officer + $consignment + [
                'entry_type' => ['Case type', 'select', ['Complaint', 'Service case']],
                'target_date' => ['Target date', 'date'], 'resolved_date' => ['Resolved date', 'date'],
                'issue' => ['Issue / requested action', 'textarea'], 'resolution' => ['Resolution', 'textarea'],
            ] + $note,
            'arrival' => ['event_date' => ['Received date', 'date'], 'reference' => ['Consignment reference', 'text']] + $market + $mode + ['batch_ref' => ['Cargo / batch reference', 'text']] + $note,
            'trip' => ['event_date' => ['Departure date', 'date'], 'reference' => ['Trip reference', 'text'],
                'driver_id' => ['Driver', 'driver'], 'vehicle' => ['Vehicle registration', 'text'], 'route' => ['Route / stops', 'text'], 'resolved_date' => ['Return date', 'date']] + $note,
            'delivery' => ['event_date' => ['Delivery / attempt date', 'date'], 'reference' => ['Delivery reference', 'text']] + $client + $consignment + ['destination' => ['Destination', 'select', ['Kabwe', 'Ndola', 'Kitwe']]] + $mode + [
                'trip_ref' => ['Trip reference', 'text'], 'status' => ['Status', 'select', ['Pending', 'Delivered', 'Failed']],
                'pod_ref' => ['Proof of delivery reference', 'text'],
            ] + $note,
            'storage' => ['event_date' => ['Transaction date', 'date'], 'reference' => ['Storage entry reference', 'text'], 'invoice_ref' => ['Invoice / receipt reference', 'text']] + $client + $officer + $consignment + $destination + $mode + [
                'entry_type' => ['Entry type', 'select', ['Billed', 'Received', 'Waiver']],
                'currency' => ['Currency', 'currency'], 'amount' => ['Amount', 'money'], 'approval_ref' => ['Waiver approval reference', 'text'],
            ] + $note,
            default => abort(404),
        };
    }

    public static function kindLabel(string $kind): string
    {
        return ['contact' => 'Contacts', 'case' => 'Cases', 'arrival' => 'Consignments received', 'delivery' => 'Deliveries', 'trip' => 'Trips', 'storage' => 'Storage transactions'][$kind];
    }

    public static function entryLabel(string $kind): string
    {
        return ['contact' => 'contact', 'case' => 'case', 'arrival' => 'consignment receipt', 'delivery' => 'delivery', 'trip' => 'trip', 'storage' => 'storage transaction'][$kind];
    }
}
