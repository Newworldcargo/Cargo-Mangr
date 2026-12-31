@if ($shipment->warehouse_received_name)
    <span>{{ $shipment->warehouse_received_name }}{{ $shipment->warehouse_received_code ? ' ('.$shipment->warehouse_received_code.')' : '' }}</span>
@elseif ($shipment->warehouse_received_at)
    <span class="text-muted">Receiving warehouse unverified</span>
@else
    <span class="text-muted">Awaiting WMS check-in</span>
@endif

@php($holding = ($storageFees ?? collect())->get($shipment->id))
@if (!empty($holding['stock_present']) && !empty($holding['warehouse']) && ($holding['closed_reason'] ?? null) !== 'collected'
    && (int) ($holding['warehouse_id'] ?? 0) !== (int) $shipment->warehouse_received_id)
    <small class="d-block text-muted">Current WMS location {{ $holding['warehouse'] }}</small>
@endif
