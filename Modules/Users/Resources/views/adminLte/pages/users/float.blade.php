@extends('users::adminLte.layouts.master')
@section('pageTitle', 'Float & earnings')
@section('content')
@php
    $url = route('shipment.float', ['user'=>$wallet->user,'app'=>$wallet->role]);
    $defaults = ['engagement'=>'external','mode'=>'balance','minimum'=>0,'fee'=>0,'fee_bps'=>0,'commission'=>0,
        'commission_bps'=>0,'cutoff'=>'00:00','alert'=>0,'topup_min'=>100,'topup_max'=>100000];
    $type = $operator->grant->engagement ?? ($wallet->role === 'agent' && !$operator->grant->partner_organization ? 'internal' : 'external');
    $r = $wallet->rules + ['engagement'=>$type,'mode'=>$type === 'internal' ? 'exempt' : 'balance'] + $defaults;
    $fields = ['minimum'=>'Retained minimum','fee'=>'Daily or fixed fee','fee_bps'=>'Delivery fee (basis points)',
        'commission'=>'Fixed commission','commission_bps'=>'Commission (basis points)','alert'=>'Low balance alert',
        'topup_min'=>'Minimum purchase','topup_max'=>'Maximum purchase'];
@endphp
<div class="container py-3">
    <a href="{{ route('shipment.team',$wallet->role === 'agent' ? 'partners' : 'link-driver') }}">← Shipment Team</a>
    <h2 class="my-3">{{ $operator->user->name }} · {{ ucfirst($wallet->role) }}</h2>
    @if(session('saved'))<div class="alert alert-success">Decision saved.</div>@endif
    @foreach($errors->all() as $error)<div class="alert alert-danger">{{ $error }}</div>@endforeach
    <div class="card"><div class="card-body">
        <h4>Float &amp; earnings · {{ $summary['mode'] }}</h4>
        @if($wallet->terms)
            @foreach(['availableMinor'=>'Available','reservedMinor'=>'Reserved','pendingCommissionMinor'=>'Commission pending review'] as $key=>$label)
                <span class="mr-4">{{ $label }} <strong>ZMW {{ number_format($summary[$key]/100,2) }}</strong></span>
            @endforeach
            <p>{{ $summary['reasonCode'] }}</p>
        @else
            <p>{{ $summary['eligible'] ? 'Existing availability rules apply until a plan is approved.' : 'An approved float plan is required to go online.' }}</p>
        @endif
    </div></div>
    <div class="card"><div class="card-body">
        <h4>{{ $pending ? 'Review proposed changes' : 'Propose terms' }}</h4>
        <p>Amounts are in ngwee (100 = K1). Rates use basis points (100 = 1%). Set unused values to zero. Percentage plans use the local ZMW booking quote. Commission stays pending review.</p>
        <p>Balance and per-delivery plans have no expiry. Daily access starts on confirmed go-online and ends at the Lusaka cutoff. Approval takes the operator offline for new work.</p>
        @if($pending)
            <p>Submitted by #{{ $pending->author }} · {{ $pending->reason }}</p>
            <table class="table"><thead><tr><th>Setting</th><th>Current</th><th>Proposed</th></tr></thead><tbody>
            @foreach(json_decode($pending->rules,true) as $key=>$value)
                <tr><td>{{ $fields[$key] ?? ucfirst($key) }}</td><td>{{ $wallet->rules[$key] ?? '—' }}</td><td>{{ $value }}</td></tr>
            @endforeach
            </tbody></table>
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
                    <label class="col-md-4">{{ ucfirst($key) }}<select class="form-control" name="{{ $key }}">
                        @foreach($options as $value=>$label)<option value="{{ $value }}" {{ old($key,$r[$key]) === $value ? 'selected' : '' }}>{{ $label }}</option>@endforeach
                    </select></label>
                @endforeach
                <label class="col-md-4">Daily cutoff (Lusaka)<input class="form-control" type="time" required name="cutoff" value="{{ old('cutoff',$r['cutoff']) }}"></label>
                @foreach($fields as $key=>$label)
                    <label class="col-md-4">{{ $label }}<input class="form-control" required type="number" step="1" min="0" name="{{ $key }}" value="{{ old($key,$r[$key]) }}"></label>
                @endforeach
                </div>
                <label class="d-block">Reason<input class="form-control" required maxlength="255" name="reason"></label>
                <button class="btn btn-primary" name="action" value="propose">Submit for approval</button>
            </form>
        @else
            Another administrator must manage your terms.
        @endif
    </div></div>
    <div class="card"><div class="card-body"><h4>Recent decisions</h4>
        @foreach($history as $item)<p>#{{ $item->id }} · {{ $item->updated_at }} · {{ $item->status }} · {{ $item->reason }}</p>@endforeach
    </div></div>
</div>
@endsection
