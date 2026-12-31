<div class="card mb-3 border border-warning"><div class="card-body p-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap">
        <h4 class="h5 mb-2">{{ ucfirst(str_replace('_', ' ', $incident->issue)) }} · #{{ $incident->id }}</h4>
        <span class="badge badge-warning mb-2">{{ ucfirst(str_replace('_', ' ', $incident->status)) }}</span>
    </div>
    <p>Custody · {{ ucfirst($incident->custodian ?? 'Awaiting collection') }}. Delivery actions are paused.</p>
    @if($incident->status === 'review')
        <p>Review by {{ $incident->review_by }} ({{ config('app.timezone') }}).</p>
    @else
        <p>{{ $incident->decision_note }}</p>
    @endif
    @if($incident->status === 'return_authorized')
        <p class="mb-0">Waiting for the {{ $incident->custodian }} to scan the parcel at the branch.</p>
    @else
        <form action="{{ route('shipments.dispatch.store', $item->id) }}" method="POST">
            @csrf
            <input type="hidden" name="mobile_action" value="incident">
            <input type="hidden" name="assignment" value="{{ $job->id }}">
            <input type="hidden" name="revision" value="{{ $job->revision }}">
            @if($incident->status === 'tendered')
                <label class="d-block">Scan the parcel only after taking custody at the branch
                    <input class="form-control" name="reference" maxlength="80" autocomplete="off" required>
                </label>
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
                <label class="d-block">Review notes
                    <input class="form-control" name="note" minlength="5" maxlength="300" required>
                </label>
                <button class="btn btn-primary" type="submit">Record decision</button>
            @endif
        </form>
    @endif
</div></div>
