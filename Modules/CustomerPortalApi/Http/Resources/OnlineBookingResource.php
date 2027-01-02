<?php

namespace Modules\CustomerPortalApi\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class OnlineBookingResource extends JsonResource
{
    public function toArray($request)
    {
        $status = $this->status === 'accepted' ? 'booking_confirmed'
            : ($this->status === 'rejected' ? 'cancelled' : 'pending');
        $statusLabel = $this->status === 'accepted' ? 'Booking accepted'
            : ($this->status === 'rejected' ? 'Booking declined' : 'Awaiting review');

        $cancelled = $this->status === 'cancelled';
        $canCancel = $this->service === 'local' && $this->status === 'pending' && !$this->shipment_id;
        if ($cancelled) {
            $status = 'cancelled';
            $statusLabel = 'Cancelled by you';
        }

        return [
            'id' => 'booking-' . $this->id,
            'bookingId' => (string) $this->id,
            'trackingNumber' => $this->shipment?->code ?: $this->reference,
            'reference' => $this->reference,
            'shipmentId' => $this->shipment_id ? (string) $this->shipment_id : null,
            'customerId' => (string) $this->client_id,
            'service' => $this->service,
            'transportMode' => $this->transport_mode,
            'packageName' => $this->payload['cargoRows'][0]['name'] ?? 'Online booking request',
            'parcelOwner' => $this->recipient_name,
            'origin' => $this->pickup_address,
            'destination' => $this->destination_address,
            'status' => $status,
            'statusLabel' => $statusLabel,
            'price' => [
                'currency' => $this->currency,
                'amountMinor' => (int) round(((float) $this->quoted_amount) * 100),
            ],
            'progress' => 0,
            'events' => $cancelled ? [[
                'id' => 'booking-cancelled-' . $this->id,
                'label' => $statusLabel, 'detail' => 'This request has been cancelled.',
                'occurredAt' => optional($this->processed_at)->toIso8601String(),
                'displayTime' => optional($this->processed_at)->format('M j, Y g:i A'),
                'complete' => true, 'current' => true,
            ]] : [[
                'id' => 'booking-submitted-' . $this->id,
                'label' => 'Booking request received',
                'detail' => 'New World Cargo will review this request before creating a shipment.',
                'occurredAt' => optional($this->submitted_at)->toIso8601String(),
                'displayTime' => optional($this->submitted_at)->format('M j, Y g:i A'),
                'complete' => true,
                'current' => true,
            ]],
            'allowedActions' => $canCancel ? ['report_issue','cancel'] : ['report_issue'],
            // An unconverted local request has no cancellation charge.
            'cancellationFeeMinor' => $cancelled && !$this->shipment_id && $this->service === 'local' ? 0 : null,
            'revision' => $cancelled ? 2 : 1,
            'updatedAt' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
