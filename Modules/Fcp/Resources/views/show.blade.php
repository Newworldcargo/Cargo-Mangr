@extends('cargo::adminLte.layouts.master')
@section('pageTitle',$ledger::transactionReference($record))
@section('content')
<div class="fcp">
    @include('fcp::style')
    <a class="fcp-back-link" href="{{ route('fcp.index') }}"><i class="fas fa-arrow-left" aria-hidden="true"></i> Transactions</a>
    <header class="fcp-header">
        <div>
            <h1>{{ $ledger::transactionReference($record) }}</h1>
            <p>{{ $record->route }} · {{ \Illuminate\Support\Carbon::parse($record->created_at)->format('d M Y, H:i') }}</p>
        </div>
        <div class="fcp-actions">
            <span class="fcp-state fcp-state--{{ $record->status === 'paid' ? 'paid' : 'pending' }}">{{ $record->status === 'paid' ? 'Paid' : 'Pending supplier receipt' }}</span>
            @include('fcp::partials.transaction-actions', ['transaction' => $record])
            <div class="dropdown">
                <button type="button" class="btn btn-outline-secondary dropdown-toggle" id="fcp-download" data-toggle="dropdown" aria-expanded="false">
                    <i class="fas fa-download" aria-hidden="true"></i>
                    {{ $record->status === 'paid' && $record->received_at ? 'Download receipt' : 'Download summary' }}
                </button>
                <div class="dropdown-menu dropdown-menu-right" aria-labelledby="fcp-download">
                    <a class="dropdown-item" href="{{ route('fcp.receipt.image', [$record->id, $record->version]) }}">
                        <i class="far fa-image fa-fw mr-1" aria-hidden="true"></i> Image (PNG)
                    </a>
                    <a class="dropdown-item" href="{{ route('fcp.receipt', ['id' => $record->id, 'version' => $record->version, 'download' => 1]) }}">
                        <i class="far fa-file-pdf fa-fw mr-1" aria-hidden="true"></i> PDF
                    </a>
                </div>
            </div>
            @if ($record->status === 'paid' && $record->received_at)
                <a class="btn btn-primary" href="{{ route('fcp.receipt', [$record->id, $record->version]) }}">
                    <i class="fas fa-receipt" aria-hidden="true"></i> View receipt
                </a>
            @endif
        </div>
    </header>

    <div class="fcp-details">
        <section class="card mb-0" aria-labelledby="fcp-transaction-parties">
            <div class="card-body">
                <h2 id="fcp-transaction-parties">Transaction details</h2>
                <dl class="fcp-fields fcp-fields--split mt-4">
                    <div><dt>Client</dt><dd>{{ $record->client_name }}</dd></div>
                    <div><dt>Supplier</dt><dd>{{ $record->supplier_name }}</dd></div>
                    @if ($record->supplier_phone)
                        <div><dt>Supplier phone</dt><dd>{{ $record->supplier_phone }}</dd></div>
                    @endif
                    @if ($record->supplier_email)
                        <div><dt>Supplier email</dt><dd>{{ $record->supplier_email }}</dd></div>
                    @endif
                    <div><dt>Supplier invoice</dt><dd>{{ $record->invoice_reference ?: '—' }}</dd></div>
                    <div><dt>Exchange rate</dt><dd>1 {{ $record->currency }} = {{ $record->exchange_rate }} {{ $record->supplier_currency }}</dd></div>
                    <div><dt>Supplier receives</dt><dd>{{ $record->supplier_currency }} {{ number_format($record->supplier_amount, 2) }}</dd></div>
                    @if ($record->funded_at)
                        <div><dt>Customer funds</dt><dd>Confirmed · {{ \Modules\Fcp\Services\FcpCustomerRequests::PAYMENT_METHODS[$record->funding_method] ?? 'Payment' }}</dd></div>
                        <div><dt>Collection reference</dt><dd>{{ $record->funding_reference }}</dd></div>
                        <div><dt>Payment request</dt><dd><a href="{{ route('fcp.customer-requests.show', $record->customer_request_id) }}">FCP-R-{{ $record->customer_request_id }}</a></dd></div>
                    @endif
                </dl>
                @if ($record->notes)
                    <div class="mt-4 border-top pt-3"><h3>Notes</h3><p class="fcp-note mt-2 mb-0">{{ $record->notes }}</p></div>
                @endif
            </div>
        </section>
        <section class="card mb-0" aria-labelledby="fcp-transaction-summary">
            <div class="card-body">
                <h2 id="fcp-transaction-summary">Payment summary</h2>
                <div class="fcp-total mt-3">
                    <div class="d-flex justify-content-between flex-wrap"><span>Transaction amount</span><span>{{ $record->currency }} {{ number_format($record->amount, 2) }}</span></div>
                    <div class="d-flex justify-content-between flex-wrap mt-2"><span>Handling fee ({{ $record->fee_bps / 100 }}%)</span><span>{{ $record->currency }} {{ number_format($record->handling_fee, 2) }}</span></div>
                    <div class="d-flex justify-content-between align-items-baseline flex-wrap mt-3"><span>Total funds</span><strong>{{ $record->currency }} {{ number_format($record->total_funds, 2) }}</strong></div>
                </div>
                @if ($record->status === 'paid')
                    <div class="alert alert-success mt-3 mb-0">Full supplier receipt confirmed on {{ $record->received_at }}. Reference: {{ $record->payment_reference }}.</div>
                @endif
            </div>
        </section>
    </div>
@if($record->status==='pending' && $ledger->allowed(auth()->user(),'confirm-paid'))<form class="card mt-4" method="post" action="{{ route('fcp.paid',$record->id) }}">@csrf<input type="hidden" name="version" value="{{ $record->version }}"><div class="card-body"><h2>Confirm supplier receipt</h2><p class="mt-2">Mark Paid only after the supplier has received the full {{ $record->supplier_currency }} {{ number_format($record->supplier_amount,2) }}.</p><div class="fcp-grid"><div><label for="received_at">Received date and time ({{ config('app.timezone') }})</label><input id="received_at" name="received_at" type="datetime-local" class="form-control" value="{{ old('received_at',now()->format('Y-m-d\TH:i')) }}" max="{{ now()->format('Y-m-d\TH:i') }}" required></div><div><label for="payment_reference">Payment / confirmation reference</label><input id="payment_reference" name="payment_reference" class="form-control" maxlength="160" required value="{{ old('payment_reference') }}"></div></div><label class="d-flex align-items-center my-4" style="gap:12px"><input type="checkbox" name="confirmed" value="1" required> I confirm the receiver / supplier received the full amount.</label><button class="btn btn-primary">✓ Mark Paid</button></div></form>@endif
@if(($record->status === 'paid' && $ledger->allowed(auth()->user(), 'supervise')) || ($record->status === 'pending' && !$record->funded_at && $ledger->canOverrideFee(auth()->user())))<details class="card mt-4"><summary>{{ $record->status === 'paid' ? 'Supervisor · Correct payment confirmation' : 'Adjust handling fee' }}</summary><form method="post" action="{{ route($record->status==='paid'?'fcp.reopen':'fcp.fee',$record->id) }}" class="card-body">@csrf<input type="hidden" name="version" value="{{ $record->version }}">@if($record->status==='pending')<label for="fee_percent">Handling fee (%)</label><input id="fee_percent" name="fee_percent" class="form-control mb-3" type="number" min="0" max="100" step="0.01" required value="{{ $record->fee_bps/100 }}">@else<p>Reopen only to correct an incorrect confirmation. The original confirmation stays in the audit history.</p>@endif<label for="reason">Reason</label><textarea id="reason" name="reason" class="form-control" minlength="5" maxlength="500" required></textarea><button class="btn btn-primary mt-3">{{ $record->status==='paid'?'Reopen as pending':'Update handling fee' }}</button></form></details>@endif
<section class="card mt-4"><div class="card-body"><h2>History</h2>@foreach($events as $event)<div class="fcp-audit"><strong>{{ ucfirst(str_replace('_',' ',$event->event)) }}</strong><br><small>{{ $event->actor ?: 'Former staff member' }} · {{ $event->created_at }}</small>@php($details=json_decode($event->details,true))@if(isset($details['fee_override']))<p class="mb-0 mt-2">Handling fee: {{ $details['fee_override']['default_bps'] / 100 }}% → {{ $details['fee_override']['applied_bps'] / 100 }}%. {{ $details['fee_override']['reason'] }}</p>@endif @if(!empty($details['reason']))<p class="mb-0 mt-2">{{ $details['reason'] }}</p>@endif @if($event->event==='fee_changed')<p class="mb-0">Fee: {{ $details['before']['fee_bps']/100 }}% → {{ $details['after']['fee_bps']/100 }}%. Total: {{ $record->currency }} {{ $details['before']['total_funds'] }} → {{ $details['after']['total_funds'] }}</p>@endif @if($event->event==='supplier_received')<p class="mb-0">Received {{ $details['received_at'] }} · {{ $details['reference'] }}</p>@endif @if($event->event==='reopened')<p class="mb-0">Previous reference: {{ $details['previous_payment_reference'] }}</p>@endif</div>@endforeach</div></section></div>
@endsection
