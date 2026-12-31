@php($storage = ($storageFees ?? collect())->get($shipment->id))
@if (isset($storage['stay_key']))
    <span class="font-weight-bold">K{{ number_format($storage['outstanding_minor'] / 100, 2) }}</span>
    <small class="d-block text-muted">{{ ucfirst($storage['cargo_type']) }} · {{ $storage['billable_days'] }} days · starts {{ $storage['billing_starts'] }}</small>
    @if ($storage['stage'] === 'closed')<small class="text-success">Accrual stopped {{ $storage['stopped_on'] ?? '' }}</small>
    @elseif ($storage['stage'] === 'upcoming')<small class="text-warning">Billing soon</small>
    @elseif ($storage['outstanding_minor'] > 0 && $storage['as_of'] >= $storage['due_on'])<small class="text-danger">Payment due</small>@endif
    @if($storage['legacy_review'])<small class="text-warning">Review earlier charge</small>@endif
@elseif (($storage['stage'] ?? null) === 'closed')
    <small>Storage closed {{ $storage['stopped_on'] ?? '' }}</small>
@elseif (($storage['stage'] ?? null) === 'unavailable')
    <small>WMS unavailable</small>
@elseif (($storage['stage'] ?? null) === 'review')
    <small>Stock review required</small>
@else
    <small class="text-muted">—</small>
@endif
