@extends('users::adminLte.layouts.master')
@section('pageTitle', 'Float & earnings')
@section('content')
@php
    $url = route('shipment.float', ['user'=>$wallet->user,'app'=>$wallet->role]);
    $defaults = ['engagement'=>'external','mode'=>'balance','minimum'=>0,'fee'=>0,'fee_bps'=>0,'commission'=>0,
        'commission_bps'=>0,'cutoff'=>'00:00','alert'=>0,'topup_min'=>100,'topup_max'=>100000];
    $type = $operator->grant->engagement ?? ($wallet->role === 'agent' && !$operator->grant->partner_organization ? 'internal' : 'external');
    $locked = isset($operator->grant->engagement) || $wallet->role === 'agent';
    $current = $wallet->rules;
    if ($locked && ($current['engagement'] ?? $type) !== $type) {
        $current = [];
    }
    $r = $current + ['engagement'=>$type,'mode'=>$type === 'internal' ? 'exempt' : 'balance'] + $defaults;
    $reasons = ['TERMS_REVIEW'=>'A new membership needs a fresh plan approval.',
        'FLOAT_REQUIRED'=>'More float is required to go online.',
        'DAILY_CONFIRMATION'=>'The operator must confirm the daily fee before going online.'];
    $fields = ['minimum'=>'Retained minimum','fee'=>'Daily or fixed fee','fee_bps'=>'Delivery fee (basis points)',
        'commission'=>'Fixed commission','commission_bps'=>'Commission (basis points)','alert'=>'Low balance alert',
        'topup_min'=>'Minimum purchase','topup_max'=>'Maximum purchase'];
@endphp
<div class="team-float">
    <a href="{{ route('shipment.team',$wallet->role === 'agent' ? 'partners' : 'link-driver') }}">← Shipment Team</a>
    <h3 class="my-3">{{ $operator->user->name }} · {{ ucfirst($wallet->role) }}</h3>
    @if(session('saved'))<div class="alert alert-success">Decision saved.</div>@endif
    @foreach($errors->all() as $error)<div class="alert alert-danger">{{ $error }}</div>@endforeach
    <div class="card mb-3"><div class="card-body p-4">
        <h4>Float &amp; earnings · {{ $summary['mode'] }}</h4>
        @if($wallet->terms)
            <div class="row my-3">
            @foreach(['availableMinor'=>'Available','reservedMinor'=>'Reserved','pendingCommissionMinor'=>'Commission pending review'] as $key=>$label)
                <div class="col-md-4 mb-2"><div class="bg-light rounded p-3">{{ $label }}
                    <strong class="d-block">ZMW {{ number_format($summary[$key]/100,2) }}</strong>
                </div></div>
            @endforeach
            </div>
            <p>Commission per confirmed delivery
                <strong>{{ $summary['commissionBps'] ? number_format($summary['commissionBps']/100,2).'%' : 'ZMW '.number_format($summary['fixedCommissionMinor']/100,2) }}</strong>
            </p>
            @if($summary['reasonCode'])
                <div class="alert alert-warning" data-reason="{{ $summary['reasonCode'] }}">
                    {{ $reasons[$summary['reasonCode']] }}
                    @if($summary['reasonCode'] === 'FLOAT_REQUIRED')Shortfall of ZMW {{ number_format($summary['shortfallMinor']/100,2) }}.@endif
                </div>
            @else
                <span class="badge badge-success">Eligible to go online</span>
            @endif
        @else
            <p>{{ $summary['mode'] === 'exempt' ? 'Internal staff can work without purchasing float.' : ($summary['eligible'] ? 'Existing availability rules apply until a plan is approved.' : 'An approved float plan is required to go online.') }}</p>
        @endif
    </div></div>
    <div class="card mb-3"><div class="card-body p-4">
        <h4>{{ $pending ? 'Review proposed changes' : 'Propose terms' }}</h4>
        <p>Amounts are in ngwee (100 = K1). Rates use basis points (100 = 1%). Set unused values to zero. Percentage plans use the local ZMW booking quote. Commission stays pending review.</p>
        <p>Balance and per-delivery plans have no expiry. Daily access starts on confirmed go-online and ends at the Lusaka cutoff. Approval takes the operator offline for new work.</p>
        @if($pending)
            <p>Submitted by #{{ $pending->author }} · {{ $pending->reason }}</p>
            <div class="table-responsive"><table class="table"><thead><tr><th>Setting</th><th>Current</th><th>Proposed</th></tr></thead><tbody>
            @foreach(json_decode($pending->rules,true) as $key=>$value)
                <tr><td>{{ $fields[$key] ?? ucfirst($key) }}</td><td>{{ $wallet->rules[$key] ?? '—' }}</td><td>{{ $value }}</td></tr>
            @endforeach
            </tbody></table></div>
            @if($actor->id != $wallet->user)
            <form method="post" action="{{ $url }}">@csrf
                <input type="hidden" name="proposal" value="{{ $pending->id }}">
                @if($actor->id != $pending->author)<button class="btn btn-primary" name="action" value="approve">Approve</button>@endif
                <button class="btn btn-light" name="action" value="reject">Reject or withdraw</button>
            </form>
            @endif
        @elseif($actor->id != $wallet->user)
            <form method="post" action="{{ $url }}">@csrf
                <input type="hidden" name="previous" value="{{ $wallet->terms->id ?? 0 }}">
                <input type="hidden" name="grant" value="{{ $operator->grant->id }}">
                <div class="row">
                @foreach(['engagement'=>['internal'=>'Internal','external'=>'External'],'mode'=>['balance'=>'Minimum balance only','fixed'=>'Fixed per delivery','percentage'=>'Percentage per delivery','daily'=>'Daily access','exempt'=>'Exempt']] as $key=>$options)
                    <label class="col-md-4 mb-3">{{ ucfirst($key) }}<select class="form-control" name="{{ $key }}">
                        @foreach($options as $value=>$label)
                            @if($locked && ($key === 'engagement' ? $value !== $type : (($value === 'exempt') !== ($type === 'internal')))) @continue @endif
                            <option value="{{ $value }}" {{ old($key,$r[$key]) === $value ? 'selected' : '' }}>{{ $label }}</option>@endforeach
                    </select></label>
                @endforeach
                <label class="col-md-4 mb-3">Daily cutoff (Lusaka)<input class="form-control" type="time" required name="cutoff" value="{{ old('cutoff',$r['cutoff']) }}"></label>
                @foreach($fields as $key=>$label)
                    <label class="col-md-4 mb-3">{{ $label }}{{ str_ends_with($key,'_bps') ? '' : ' (ngwee)' }}<input class="form-control" required type="number" step="1" min="0" name="{{ $key }}" value="{{ old($key,$r[$key]) }}"></label>
                @endforeach
                </div>
                <label class="d-block mb-3">Reason<input class="form-control" required maxlength="255" name="reason" value="{{ old('reason') }}"></label>
                <p class="text-muted">For a fixed salary without delivery commissions, enter zero in both commission fields. Payroll is managed separately.</p>
                <button class="btn btn-primary" name="action" value="propose">Submit for approval</button>
            </form>
        @else
            Another administrator must manage your terms.
        @endif
    </div></div>
    @if($wallet->terms || $statement->total() || $reconciliation['issues'] || $reconciliation['purchases']->isNotEmpty())
        <div class="card mb-3"><div class="card-body p-4">
            <h4>Wallet reconciliation</h4>
            <div class="d-flex flex-wrap gap-4 my-3">
                <span>Float before reservations <strong>ZMW {{ number_format($reconciliation['float']/100, 2) }}</strong></span>
                <span>Net commission <strong>ZMW {{ number_format($reconciliation['commission']/100, 2) }}</strong></span>
            </div>
            @if($reconciliation['balanceWarning'])
                <div class="alert alert-warning">Check the available balance, reservations and pending commission before settlement.</div>
            @endif
            @if($reconciliation['issues'])
                <div class="alert alert-warning">Entries requiring review · {{ $reconciliation['issues'] }}</div>
            @endif
            @foreach($reconciliation['purchases'] as $purchase)
                <p>Float purchases {{ $purchase->status === 'pending' ? 'awaiting confirmation' : 'under review' }}
                    · {{ $purchase->entries }} · ZMW {{ number_format($purchase->amount/100, 2) }}</p>
            @endforeach
            @foreach($reconciliation['approved'] as $kind => $amount)
                <p>Approved {{ $kind === 'payout' ? 'payouts' : 'refunds' }} awaiting transfer · ZMW {{ number_format($amount/100, 2) }}</p>
            @endforeach
            <details @if($reconciliation['issues']) open @endif>
                <summary class="cursor-pointer">Compare all postings in ZMW</summary>
                <div class="table-responsive">
                    <table class="table align-middle table-row-dashed">
                        <thead><tr><th>Activity</th><th>Entries</th><th>Expected</th><th>Posted</th><th>Checks</th></tr></thead>
                        <tbody>
                        @foreach($reconciliation['rows'] as $row)
                            <tr>
                                <td>{{ $row['label'] }}</td><td>{{ $row['entries'] }}</td>
                                <td>{{ number_format($row['expected']/100, 2) }}</td>
                                <td>{{ number_format($row['posted']/100, 2) }}</td>
                                <td>
                                    @if($row['missing'])<div>Missing · {{ $row['missing'] }}</div>@endif
                                    @if($row['mismatched'])<div>Mismatch · {{ $row['mismatched'] }}</div>@endif
                                    @if($row['unlinked'])<div>Unlinked · {{ $row['unlinked'] }}</div>@endif
                                    @if(!$row['missing'] && !$row['mismatched'] && !$row['unlinked'])
                                        {{ $row['entries'] ? 'Matched' : '—' }}
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                @if($reconciliation['examples'])
                    <strong>References for review · {{ count($reconciliation['examples']) }} of {{ $reconciliation['issues'] }}</strong>
                    @foreach($reconciliation['examples'] as $problem)
                        <div class="small text-break">{{ $reconciliation['rows'][$problem->kind]['label'] }} · {{ $problem->issue }} · {{ $problem->reference }}</div>
                    @endforeach
                @endif
            </details>
        </div></div>
    @endif
    @foreach($reviews as $review)
        <div class="alert alert-warning text-break">
            Purchase {{ $review->id }} · ZMW {{ number_format($review->amount_minor/100,2) }} needs provider reconciliation.
            New purchases are on hold for this role.
        </div>
    @endforeach
    <div class="card mb-3"><div class="card-body p-4">
        <h4>Operator statement</h4>
        <p>Refunds and payouts stop at approval. Only fee and commission reversals post a correcting entry on staging.</p>
        <div class="table-responsive">
            <table class="table align-middle table-row-dashed">
                <thead><tr><th>Activity</th><th>Reference</th><th>ZMW</th><th>Review</th></tr></thead>
                <tbody>
                @forelse($statement as $entry)
                    @php
                        $options = \Modules\Cargo\Services\Mobile\OperatorSettlement::OPTIONS[$entry->kind] ?? [];
                        $decisions = $cases->get($entry->id, collect());
                        $active = $decisions->firstWhere('open_entry',$entry->id);
                    @endphp
                    <tr>
                        <td>{{ ucfirst(str_replace('_',' ',$entry->kind)) }}<br><small>{{ $entry->created_at }}</small></td>
                        <td class="text-break">{{ $entry->reference }}</td>
                        <td>{{ number_format($entry->amount_minor/100,2) }}</td>
                        <td>
                            @foreach($decisions as $case)
                                <details><summary>{{ ucfirst($case->kind) }} · {{ $case->status }}</summary>
                                    {{ $case->id }} · {{ $case->reason }} · Requested by #{{ $case->author }}
                                    @if($case->reviewer) · Reviewed by #{{ $case->reviewer }} @endif
                                </details>
                            @endforeach
                            @if($actor->id != $wallet->user && $options)
                                @if(!$active)
                                    <details><summary>Request review</summary>
                                        <form method="post" action="{{ $url }}">@csrf
                                            <input type="hidden" name="entry" value="{{ $entry->id }}">
                                            <input type="hidden" name="grant" value="{{ $operator->grant->id }}">
                                            <select class="form-control" name="kind" aria-label="Review type" required>
                                                <option value="">Select action</option>
                                                @foreach($options as $kind)<option value="{{ $kind }}">{{ ucfirst($kind) }}</option>@endforeach
                                            </select>
                                            <label>Reason<input class="form-control" name="reason" required maxlength="255"></label>
                                            <button class="btn btn-sm btn-primary" name="action" value="submit_case">Submit for review</button>
                                        </form>
                                    </details>
                                @elseif($active->status === 'pending' && $actor->id != $active->author)
                                    <form method="post" action="{{ $url }}">@csrf
                                        <input type="hidden" name="entry" value="{{ $entry->id }}">
                                        <input type="hidden" name="case" value="{{ $active->id }}">
                                        @if($active->grant_id == $operator->grant->id)
                                            <button class="btn btn-sm btn-primary" name="action" value="approve_case">Approve {{ $active->kind }}</button>
                                        @endif
                                        <button class="btn btn-sm btn-light" name="action" value="reject_case">Reject</button>
                                    </form>
                                @endif
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4">No wallet activity yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        {{ $statement->links() }}
    </div></div>
    <div class="card mb-3"><div class="card-body p-4"><h4>Recent decisions</h4>
        @foreach($history as $item)<p>#{{ $item->id }} · {{ $item->updated_at }} · {{ $item->status }} · {{ $item->reason }}</p>@endforeach
    </div></div>
</div>
@endsection
