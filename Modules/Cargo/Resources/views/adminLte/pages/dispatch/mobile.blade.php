@extends('cargo::adminLte.layouts.master')
@section('pageTitle', 'Mobile delivery')
@section('content')
<div class="mx-auto" style="max-width:980px">
    <a class="btn btn-sm btn-light mb-3" href="{{ route('shipments.dispatch.index') }}"><i class="fas fa-arrow-left mr-2"></i>Dispatch</a>
    @if(session('dispatch_message'))<div class="alert alert-success">{{ session('dispatch_message') }}</div>@endif
    @foreach($errors->all() as $error)<div class="alert alert-danger" role="alert">{{ $error }}</div>@endforeach
    <div class="card mb-3"><div class="card-body p-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
            <h3 class="h4 mb-0">{{ $item->code }}</h3>
            <a class="btn btn-light btn-sm" href="{{ request()->fullUrl() }}"><i class="fas fa-sync-alt mr-1"></i> Refresh</a>
        </div>
        <div class="row">
            <div class="col-sm-4 mb-2"><small class="text-muted d-block">Branch</small>{{ $item->branch?->name }}</div>
            <div class="col-sm-4 mb-2"><small class="text-muted d-block">Assigned driver</small>{{ $job && \Modules\Cargo\Services\Mobile\Dispatch::direct($job) ? 'Direct rider' : ($item->captain?->name ?? 'Unassigned') }}</div>
            <div class="col-sm-4 mb-2"><small class="text-muted d-block">Delivery status</small>
                {{ $job ? (\Modules\Cargo\Services\Mobile\Dispatch::expired($job) ? 'Expired' : ucfirst(str_replace('_',' ',$job->state))) : 'Queued' }}
            </div>
        </div>
    </div></div>
    @if($booking || !$cleared)
        <div class="card mb-3"><div class="card-body p-4">
            <h4 class="h5">Customer payment</h4>
            @if($bill)
                <p>{{ $bill->currency }} {{ number_format($bill->total,2) }} · {{ $bill->receipt_number }} · @php($riderFare = \Modules\Cargo\Services\Mobile\RiderFare::find($item->id))
                {{ $cleared || $riderFare?->settled_at ? 'Payment verified' : ($riderFare?->reported_at ? 'Rider collection awaiting customer confirmation' : ($riderFare ? 'Payment due by delivery' : 'Payment verification required')) }}</p>
            @elseif($canIssue)
                <form action="{{ route('shipments.dispatch.store',$item->id) }}" method="POST">
                    @csrf
                    <label class="d-block">Delivery charge (ZMW)
                        <input class="form-control" type="number" step=".01" min=".01" max="9999999.99" name="price" required
                            @if($booking->quoted_amount > 0) readonly value="{{ $booking->quoted_amount }}" @endif>
                    </label>
                    <label class="d-block my-3"><input type="checkbox" required name="confirm" value="1"> I checked the booking, route and charge. Payment follows the selected delivery policy.</label>
                    <input type="hidden" name="auto_dispatch" value="0">
                    @if($grams = \Modules\Cargo\Services\Mobile\DeliveryMatching::defaultLoad($item))
                        <label class="d-block mb-3">
                            <input type="checkbox" name="auto_dispatch" value="1" checked>
                            Confirm {{ number_format($grams) }} g and search for {{ \Modules\Cargo\Services\Mobile\DeliveryMatching::riderTrip($item,$grams) ? 'a direct rider' : 'a team' }} for 15 minutes.
                            {{ \Modules\Cargo\Services\Mobile\DeliveryMatching::riderTrip($item,$grams) && \Modules\Cargo\Services\Mobile\RiderFare::policy() !== 'prepaid' ? 'Payment due by delivery.' : 'Payment required before dispatch.' }}
                        </label>
                    @endif
                    <button class="btn btn-primary" name="mobile_action" value="bill">Issue invoice</button>
                </form>
            @else
                <p>Ask Finance to verify this shipment. Drivers cannot collect payment.</p>
            @endif
        </div></div>
    @endif
    @if($count ?? null)
        @include('cargo::adminLte.pages.dispatch.branch-count')
    @endif
    @if($search && !$job && !$item->captain_id)
        <form class="card mb-3 p-4" action="{{ route('shipments.dispatch.store',$item->id) }}" method="POST">
            @csrf
            <h4 class="h5">Automatic search queued</h4>
            <p>{{ $search->mass_g }} g · @if($search->state === 'awaiting_payment')
                {{ $cleared ? 'Payment received. Review dispatch activation.' : 'The 15-minute search starts after verified payment.' }}
            @else
                Waiting for availability · Search ends {{ $search->expires_at }} (server time)
            @endif</p>
            <input type="hidden" name="request_id" value="{{ $search->id }}">
            <div><button class="btn btn-outline-secondary" name="mobile_action" value="cancel_match">Cancel search</button></div>
        </form>
    @elseif($booking && !$job && !$item->captain_id && $bill && ($cleared || $bill->status === 'pending') && $item->status_id == \Modules\Cargo\Entities\Shipment::APPROVED_STATUS
        && \Modules\Cargo\Services\Mobile\DeliveryMatching::enabled($item->branch_id))
        <form class="card mb-3" action="{{ route('shipments.dispatch.store',$item->id) }}" method="POST">
            @csrf
            <div class="card-body p-4">
                <h4 class="h5">Match a local delivery</h4>
                <p>Eligible local parcels go directly with one rider at participating branches. Other deliveries require an agent and a driver. Offers expire after 15 minutes.</p>
                <input type="hidden" name="revision" value="{{ (int) $item->revision }}">
                <label>Confirmed total weight (grams)
                    <input class="form-control" name="mass_g" type="number" min="1" max="100000000" required>
                </label>
                <div class="mt-2">
                    @if($cleared)<button class="btn btn-primary" name="mobile_action" value="match">Match and send offer</button>@endif
                    <button class="btn btn-outline-primary" name="mobile_action" value="queue_match">Auto-match for 15 minutes</button>
                </div>
                <small class="text-muted">Search follows the invoice payment policy and requires current check-ins. You can cancel before an offer is sent.</small>
            </div>
        </form>
    @endif
    @if($booking && !$job && !$item->captain_id && $cleared && $item->status_id == \Modules\Cargo\Entities\Shipment::APPROVED_STATUS
        && !$item->is_flagged && !$item->mission_id && !$item->consignment_id)
        @php($truckOptions = \Modules\Cargo\Services\Mobile\DeliveryMatching::truckOptions($item->branch_id))
        @if($truckOptions)
            <details class="card mb-3 p-4" @if(session('truck_preview.shipment') == $item->id) open @endif>
                <summary class="h5 mb-0">Check truck availability</summary>
                <form class="mt-3" action="{{ route('shipments.dispatch.store',$item->id) }}" method="POST">
                    @csrf
                    <input type="hidden" name="revision" value="{{ (int) $item->revision }}">
                    <label class="mr-2">Journey
                        <select class="form-control" name="scenario">
                            @foreach($truckOptions as $value=>$label)
                                <option value="{{ $value }}" @if(session('truck_preview.scenario') === $value) selected @endif>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="mr-2">Confirmed weight (grams)
                        <input class="form-control" name="mass_g" type="number" min="1" max="100000000" required>
                    </label>
                    <button class="btn btn-outline-primary" name="mobile_action" value="truck_preview">Check availability</button>
                </form>
                @if(session('truck_preview.shipment') == $item->id)
                    <p class="mt-2 mb-0">At last check for {{ session('truck_preview.grams') }} g
                        @foreach(session('truck_preview.legs') as $leg)
                            · {{ ucfirst($leg['resource']) }} {{ $leg['available'] ? 'candidate found' : 'unavailable' }}
                        @endforeach
                    </p>
                @endif
                <small class="text-muted">Preview only. This check leaves the booking unchanged and reserves no vehicle.</small>
            </details>
        @endif
    @endif
    @if($canOffer)
        <div class="card mb-3"><div class="card-body p-4">
            <h4 class="h5">Send mobile offer</h4>
            <p>The agent accepts first. Both operators must accept before collection.</p>
            <form action="{{ route('shipments.dispatch.store',$item->id) }}" method="POST">
                @csrf
                <input type="hidden" name="driver_id" value="{{ $item->captain_id }}">
                <input type="hidden" name="last_job" value="{{ $job->id ?? 0 }}">
                <input type="hidden" name="revision" value="{{ (int) $item->revision }}">
                <div class="row">
                    <label class="col-md-6 mb-3">Agent
                        <select class="form-control" name="agent" required>
                            <option value="">Select a branch agent</option>
                            @foreach($agents as $agent)<option value="{{ $agent->id }}">{{ $agent->name }} · #{{ $agent->id }}</option>@endforeach
                        </select>
                    </label>
                    <label class="col-md-3 mb-3">Route position<input class="form-control" type="number" name="position" min="1" max="65535" required value="1"></label>
                    <label class="col-md-3 mb-3">Offer minutes<input class="form-control" type="number" name="minutes" min="1" max="1440" required value="30"></label>
                </div>
                <button class="btn btn-primary" name="mobile_action" value="offer">Send offer</button>
            </form>
        </div></div>
    @elseif(!$active && !$item->captain && $cleared && !$search && !$job)
        <div class="alert alert-info">Assign a driver in Dispatch to send an offer.</div>
    @endif
    @if($chat)
        @include('cargo::adminLte.pages.dispatch.conversation')
    @endif
    @if($job)
        @if($incident)
            @include('cargo::adminLte.pages.dispatch.incident')
        @elseif($canOpenStaffReview)
            <form class="card card-body mb-3" action="{{ route('shipments.dispatch.store', $item->id) }}" method="POST">
                @csrf
                <input type="hidden" name="mobile_action" value="incident">
                <input type="hidden" name="assignment" value="{{ $job->id }}">
                <input type="hidden" name="revision" value="{{ $job->revision }}">
                <label>Custody review note (for example, operator unavailable)
                    <input class="form-control" name="note" required minlength="5" maxlength="300">
                </label>
                <button class="btn btn-light-primary" name="decision" value="staff_report">Open custody review</button>
            </form>
        @endif
        <div class="card"><div class="card-body p-4">
            <h4 class="h5">Assignment #{{ $job->id }} · Activity</h4>
            @if($active && $job->expires_at)
                <p>Offer expires {{ $job->expires_at }} ({{ config('app.timezone') }}).</p>
            @elseif(!$active && $job->state !== 'delivered')
                <p class="alert alert-warning">The previous assignment ended. Check both operators before sending a new offer.</p>
            @elseif($active && !$cleared)
                <p class="alert alert-warning">Payment needs review. Contact Finance and confirm custody before taking further action.</p>
            @endif
            @if($earnings->isNotEmpty())
                <details class="mb-3"><summary>Accepted terms (ZMW)</summary>
                    <p class="text-muted">These amounts were agreed on acceptance. Check Float &amp; earnings for posted entries and corrections.</p>
                    @foreach($earnings as $term)
                        <p>{{ ucfirst($term->role) }} · Fee {{ number_format($term->fee_minor/100,2) }} · Commission {{ number_format($term->commission_minor/100,2) }}</p>
                    @endforeach
                </details>
            @endif
            <div class="table-responsive"><table class="table table-row-dashed">
                <thead><tr><th>Time</th><th>Role</th><th>Action</th><th>State</th></tr></thead>
                <tbody>@foreach($events as $event)
                    <tr><td>{{ $event->created_at }}</td><td>{{ ucfirst($event->actor) }}</td><td>{{ ucfirst($event->action) }} @if(isset($event->counted_pieces)) ({{ $event->counted_pieces }}/{{ $event->expected_pieces }} pieces) @endif @if(isset($event->evidence_note))<div class="small">{{ $event->evidence_note }}</div>@endif</td><td>{{ ucfirst(str_replace('_',' ',$event->state)) }}</td></tr>
                @endforeach</tbody>
            </table></div>
        </div></div>
    @endif
</div>
@endsection
