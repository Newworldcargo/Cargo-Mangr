@php
    $lastCount = $count['last'];
    $operation = $count['next'];
    $steps = ['open'=>'Record opening count', 'close'=>'Close shift for handover', 'accept'=>'Accept handover', 'sign'=>'Sign off handover'];
    $mismatch = $lastCount?->state === 'discrepancy';
    $validTotal = $count['expected'] && (!$lastCount || $lastCount->expected == $count['expected']);
@endphp
<div class="card mb-3"><div class="card-body p-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap">
        <h4 class="h5">Branch handover</h4>
        @if($lastCount)
            <span class="badge {{ $mismatch ? 'badge-danger' : 'badge-light' }}">{{ ucfirst($lastCount->state) }}</span>
        @endif
    </div>
    <p>Holder #{{ $count['holder'] }} · Expected pieces {{ $count['expected'] ?? 'Unknown' }}
        @if($lastCount) · Shift {{ $lastCount->shift }} · Rack {{ $lastCount->rack }} @endif</p>
    @if(!$validTotal)
        <p class="text-warning">Package quantities are missing, invalid or changed. Check the shipment record before counting.</p>
    @elseif($count['allowed'])
        @if(!$lastCount)
            <p>Start only for a shift change. A new offer will wait for two staff counts and an independent supervisor’s sign-off.</p>
        @elseif($mismatch)
            <p class="alert alert-warning">Discrepancy recorded. Verify the rack, recount the pieces and explain the correction.</p>
        @endif
        <details @if($lastCount && $lastCount->state !== 'signed') open @endif>
            <summary>{{ $steps[$operation] }}</summary>
            <form class="mt-3" action="{{ route('shipments.dispatch.store', $item->id) }}" method="POST">
                @csrf
                <input type="hidden" name="mobile_action" value="branch_count">
                <input type="hidden" name="operation" value="{{ $operation }}">
                <input type="hidden" name="assignment" value="{{ $job->id }}">
                <input type="hidden" name="version" value="{{ $lastCount->id ?? 0 }}">
                <div class="row">
                    <label class="col-md-4 mb-2">Parcel reference
                        <input class="form-control" name="reference" maxlength="80" autocomplete="off" required>
                    </label>
                    <label class="col-md-3 mb-2">Shift reference
                        <input class="form-control" name="shift" maxlength="50" required
                            @if(in_array($operation, ['close','sign'])) readonly value="{{ $lastCount->shift }}" @endif>
                    </label>
                    <label class="col-md-3 mb-2">Rack
                        <input class="form-control" name="rack" maxlength="40" autocomplete="off" required>
                    </label>
                    <label class="col-md-2 mb-2">Pieces
                        <input class="form-control" name="counted" type="number" step="1" min="0" required>
                    </label>
                </div>
                <label class="d-block mb-3">Notes (required for discrepancies, recounts and sign-off)
                    <input class="form-control" name="note" minlength="5" maxlength="300" @if($mismatch || $operation === 'sign') required @endif>
                </label>
                <button class="btn btn-primary" type="submit">{{ $steps[$operation] }}</button>
            </form>
        </details>
    @else
        <p class="text-muted">{{ ['open'=>'The receiving staff member can start a count.', 'close'=>'The current holder can close this shift.', 'accept'=>'Awaiting a count by incoming staff. The outgoing holder remains responsible.', 'sign'=>'Awaiting an independent supervisor.'][$operation] }}</p>
    @endif
    @if($count['history']->isNotEmpty())
        <details class="mt-3"><summary>Recent counts</summary>
            <div class="table-responsive"><table class="table table-sm">
                <thead><tr><th>Time</th><th>Staff</th><th>Step</th><th>Shift</th><th>Rack</th><th>Pieces</th><th>Result</th><th>Notes</th></tr></thead>
                <tbody>
                @foreach($count['history'] as $entry)
                    <tr><td>{{ $entry->created_at }}</td><td>#{{ $entry->actor_id }}</td><td>{{ ucfirst($entry->operation) }}</td>
                        <td>{{ $entry->observed_shift }}</td><td>{{ $entry->observed_rack }}</td><td>{{ $entry->counted }} / {{ $entry->expected }}</td>
                        <td>{{ ucfirst($entry->state) }}</td><td>{{ $entry->note }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        </details>
    @endif
</div></div>
