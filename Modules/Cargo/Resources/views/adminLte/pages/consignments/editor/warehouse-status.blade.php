@php($locations = ($receivingWarehouses ?? collect())->get($consignment->id, collect()))
<span class="inline-flex flex-col gap-1" data-warehouse-status="{{ $consignment->id }}">
    <span class="badge {{ in_array($consignment->operational_status, ['received_at_warehouse','delivered'], true) ? 'badge-success' : ($consignment->operational_status === 'partially_received' ? 'badge-warning' : 'badge-secondary') }}" data-warehouse-status-label>{{ $consignment->operational_status_label }}</span>
    <small class="text-muted whitespace-nowrap" data-warehouse-status-count @if(!$consignment->received_shipments_count) hidden @endif>
        {{ $consignment->received_shipments_count }} / {{ $consignment->shipments_count }} checked in
    </small>
    <small class="text-muted" data-warehouse-status-locations @if(!$consignment->received_shipments_count) hidden @endif>
        @foreach($locations as $location)
            {{ $location->name }}{{ $location->code ? ' ('.$location->code.')' : '' }} · {{ $location->parcels }}@if(!$loop->last)<br>@endif
        @endforeach
        @if($consignment->received_shipments_count > $locations->sum('parcels'))
            @if($locations->isNotEmpty())<br>@endif
            Receiving warehouse unverified · {{ $consignment->received_shipments_count - $locations->sum('parcels') }}
        @endif
    </small>
</span>
