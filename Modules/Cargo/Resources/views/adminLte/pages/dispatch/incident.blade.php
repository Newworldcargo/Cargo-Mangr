<div class="card mb-3 border border-warning"><div class="card-body p-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap">
        <h4 class="h5 mb-2">{{ ucfirst(str_replace('_', ' ', $incident->issue)) }} · #{{ $incident->id }}</h4>
        <span class="badge badge-warning mb-2">{{ ucfirst(str_replace('_', ' ', $incident->status)) }}</span>
    </div>
    <p>Custody · {{ ucfirst($incident->custodian ?? 'Awaiting collection') }}. Delivery actions are paused.</p>
    @unless($canReviewIncident)
        <p class="mb-0">Another dispatch manager must review this incident.</p>
    @else
    @php($latest = $ownership->first())
    @php($owner = $latest?->owner_id)
    @php($mine = $owner == auth()->id())
    <div class="d-flex flex-wrap justify-content-between mb-3">
        <span>Reviewer · {{ !$owner ? 'Unclaimed' : ($mine ? 'You' : ($latest->actor_name ?? 'Staff #'.$owner)) }}</span>
        <span class="{{ now()->gte($incident->review_by) ? 'text-danger' : 'text-muted' }}">Review by {{ $incident->review_by }} ({{ config('app.timezone') }})</span>
    </div>
    <form class="mb-3" action="{{ route('shipments.dispatch.store', $item->id) }}" method="POST">
        @csrf
        <input type="hidden" name="mobile_action" value="ownership">
        <input type="hidden" name="assignment" value="{{ $job->id }}">
        <input type="hidden" name="incident" value="{{ $incident->id }}">
        <input type="hidden" name="version" value="{{ $latest->id ?? 0 }}">
        <input type="hidden" name="revision" value="{{ $job->revision }}">
        @if($owner)
            <label class="d-block">Reason for changing reviewer
                <input class="form-control" name="note" minlength="5" maxlength="300" required>
            </label>
        @endif
        <button class="btn btn-sm btn-light-primary" name="operation" value="{{ !$owner ? 'claim' : ($mine ? 'release' : 'takeover') }}">
            {{ !$owner ? 'Claim review' : ($mine ? 'Release review' : 'Take over review') }}
        </button>
    </form>
    @if($latest)
        <details class="mb-3">
            <summary>Recent reviewer changes</summary>
            @foreach($ownership as $change)
                <div class="small mt-2">{{ $change->created_at }} · {{ $change->actor_name ?? 'Staff #'.$change->actor_id }} · {{ ucfirst($change->action) }} {{ $change->note }}</div>
            @endforeach
        </details>
    @endif
    @if($incident->decision_note)
        <p>{{ $incident->decision_note }}</p>
    @endif
    @if($owner && !$mine)
        <p class="mb-0">Take over this review before recording a decision.</p>
    @else
        <form action="{{ route('shipments.dispatch.store', $item->id) }}" method="POST">
            @csrf
            <input type="hidden" name="mobile_action" value="incident">
            <input type="hidden" name="version" value="{{ $latest->id ?? 0 }}">
            <input type="hidden" name="assignment" value="{{ $job->id }}">
            <input type="hidden" name="revision" value="{{ $job->revision }}">
            @if($incident->status === 'return_authorized')
                <p>Waiting for the {{ $incident->custodian }} to scan the parcel at the branch. If unavailable, witness the actual physical tender; another staff member must receive it.</p>
                @if($countExpected)
                    <label class="d-block">Parcel reference <input class="form-control" name="reference" maxlength="80" required></label>
                    <label class="d-block">Count observed (expected {{ $countExpected }}) <input class="form-control" name="counted" type="number" min="0" max="2147483647" step="1" required></label>
                    <label class="d-block">Witness evidence <input class="form-control" name="note" maxlength="300" minlength="5" required></label>
                    <button class="btn btn-primary" name="decision" value="witness_tender">Record witnessed tender</button>
                @else
                    <p>Verify package quantities before witnessed tender.</p>
                @endif
            @elseif($incident->status === 'tendered' && $witnessActor == auth()->id())
                <p>Another independent staff member must take over and record receipt.</p>
            @elseif($incident->status === 'tendered')
                <label class="d-block">Scan the parcel only after taking custody at the branch
                    <input class="form-control" name="reference" maxlength="80" autocomplete="off" required>
                </label>
                @if($countExpected > 1 || $witnessActor || config('mobile_operations.piece_checks'))
                    <label class="d-block">Physical count (expected {{ $countExpected ?? 'verify with Dispatch' }})
                        <input class="form-control" name="counted" type="number" min="0" max="2147483647" step="1" required>
                    </label>
                    <label class="d-block">Evidence note (required for discrepancy)
                        <input class="form-control" name="note" maxlength="300">
                    </label>
                @endif
                <button class="btn btn-primary" name="decision" value="receive_return">Receive into branch stock</button>
            @else
                <label class="d-block">Decision
                    <select class="form-control" name="decision" required>
                        <option value="">Choose after verifying custody</option>
                        <option value="resume">Resume with the current team</option>
                        @if($incident->custodian)
                            <option value="authorize_return">Authorize return to branch</option>
                        @else
                            <option value="reassign">Release for a new offer</option>
                        @endif
                    </select>
                </label>
                @if(\Modules\Cargo\Services\Mobile\RiderFare::find($job->shipment_id)?->reported_at)
                    <label class="d-block">
                        <input type="checkbox" name="collection_resolved" value="1">
                        I reconciled the rider collection and recorded the outcome below (required for returns).
                    </label>
                @endif
                <label class="d-block">Review notes
                    <input class="form-control" name="note" minlength="5" maxlength="300" required>
                </label>
                <button class="btn btn-primary" type="submit">Record decision</button>
            @endif
        </form>
    @endif
    @endunless
</div></div>
