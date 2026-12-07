@extends('cargo::adminLte.layouts.master')
@section('pageTitle', 'ZRA sandbox setup')
@section('content')
<div class="container-fluid">
    <h1 class="h3 mb-3">ZRA sandbox setup</h1>
    @include('zra::partials.messages')
    <p><a href="{{ route('zra.index') }}">View fiscal status</a> · <a href="{{ route('zra.evidence') }}">VSDC evidence</a></p>
    <div class="alert alert-info">
        <div><strong>Sandbox branch</strong> {{ $sandboxBranch->name ?? 'Lusaka branch could not be found' }}</div>
        <div><strong>Sandbox connection</strong> {{ $connectionEnabled ? 'Enabled' : 'Disabled' }}</div>
        <div><strong>Automatic preparation for issued ZMW Sales invoices</strong> {{ $captureEnabled ? 'Enabled' : 'Disabled' }}</div>
        <div><strong>Sandbox submissions</strong> {{ $submissionEnabled ? 'Enabled' : 'Disabled' }}</div>
        @if ($sandboxBranch)<div><strong>Branch billing profile</strong> {{ $hasBillingProfile ? 'Saved' : 'Missing' }} · <a href="{{ route('billing.settings', ['branch_id' => $sandboxBranch->id]) }}">Sales settings</a></div>@endif
    </div>
    @if ($sandboxBranch && !$devices->contains(fn ($device) => $device->branch_id == $sandboxBranch->id && $device->environment === 'sandbox'))
    <div class="card"><div class="card-header"><h2 class="card-title">Register sandbox device</h2></div><div class="card-body">
        <p>Enter the identifiers ZRA assigned for this sandbox registration. Saved details will appear under Devices.</p>
        <form method="post" action="{{ route('zra.devices.store') }}">
            @csrf
            <input type="hidden" name="branch_id" value="{{ $sandboxBranch->id }}">
            <input type="hidden" name="environment" value="sandbox">
            <div class="form-group"><label for="tpin">TPIN (10 digits)</label><input id="tpin" name="tpin" value="{{ old('tpin') }}" class="form-control" required pattern="[0-9]{10}" maxlength="10" inputmode="numeric" autocomplete="off"></div>
            <div class="form-group"><label for="bhf_id">ZRA branch ID (3 digits)</label><input id="bhf_id" name="bhf_id" value="{{ old('bhf_id') }}" class="form-control" required pattern="[0-9]{3}" maxlength="3" inputmode="numeric" autocomplete="off"></div>
            <div class="form-group"><label for="serial_number">ZRA-assigned device serial number</label><input id="serial_number" name="serial_number" value="{{ old('serial_number') }}" class="form-control" required maxlength="100" autocomplete="off"></div>
            <button type="submit" class="btn btn-primary">Save uninitialized device</button>
        </form>
    </div></div>
    @endif
    <div class="card"><div class="card-header"><h2 class="card-title">Devices</h2></div><div class="card-body table-responsive"><table class="table table-striped">
        <thead><tr><th>Branch</th><th>Environment</th><th>Registration</th><th>Status</th><th>Reference data</th><th>Setup actions</th></tr></thead><tbody>
        @forelse ($devices as $device)
        <tr><td>{{ $branches->firstWhere('id', $device->branch_id)->name ?? 'Branch #'.$device->branch_id }}</td><td>{{ $device->environment === 'sandbox' ? 'Sandbox' : 'Production' }}</td>
            <td>TPIN {{ $device->tpin }}<br>ZRA branch {{ $device->bhf_id }}<br>Serial {{ $device->serial_number }}@if ($device->sdc_id)<br>SDC {{ $device->sdc_id }}@endif</td>
            <td>{{ ['uninitialized' => 'Uninitialized', 'initialized' => 'Initialized', 'initializing' => 'Pending'][$device->state] ?? 'Needs attention — reconcile with ZRA' }}
                @if ($device->initialized_at)<br>{{ $device->initialized_at }}@endif
            </td>
            <td>@foreach (['codes' => 'Codes', 'classifications' => 'Classifications'] as $dataset => $label)
                <div>{{ $label }} <small>{{ $lastSynced->get($device->id)?->firstWhere('dataset', $dataset)?->synced_at ?? 'Awaiting sync' }}</small></div>
            @endforeach</td>
            <td>@if ($connectionEnabled && $device->environment === 'sandbox' && $device->branch_id == $sandboxBranch?->id && $device->state === 'uninitialized')
                <form method="post" action="{{ route('zra.devices.initialize', $device->id) }}">@csrf<button type="submit" class="btn btn-sm btn-primary">Initialize device</button></form>
            @elseif ($connectionEnabled && $device->environment === 'sandbox' && $device->branch_id == $sandboxBranch?->id && $device->state === 'initialized')
                @foreach (['codes' => 'Sync codes', 'classifications' => 'Sync classifications'] as $dataset => $label)
                <form method="post" action="{{ route('zra.devices.synchronize', [$device->id, $dataset]) }}" class="d-inline">@csrf<button type="submit" class="btn btn-sm btn-outline-primary">{{ $label }}</button></form>
                @endforeach
            @endif</td></tr>
        @empty<tr><td colspan="6">No fiscal devices configured.</td></tr>@endforelse
        </tbody>
    </table></div></div>
</div>
@endsection
