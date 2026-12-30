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
    <div class="card mb-3"><div class="card-body p-4"><h4>Recent decisions</h4>
        @foreach($history as $item)<p>#{{ $item->id }} · {{ $item->updated_at }} · {{ $item->status }} · {{ $item->reason }}</p>@endforeach
    </div></div>
</div>
@endsection
