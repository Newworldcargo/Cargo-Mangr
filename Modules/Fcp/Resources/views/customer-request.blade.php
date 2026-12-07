@extends('cargo::adminLte.layouts.master')
@section('pageTitle', 'FCP-R-'.$record->id)
@section('content')
<div class="fcp">
    @include('fcp::style')
    <a class="fcp-back-link" href="{{ route('fcp.customer-requests') }}">
        <i class="fas fa-arrow-left" aria-hidden="true"></i> Customer requests
    </a>
    <header class="fcp-header">
        <div>
            <h1>FCP-R-{{ $record->id }}</h1>
            <p>Submitted {{ \Illuminate\Support\Carbon::parse($record->created_at)->format('d M Y, H:i') }}</p>
        </div>
        <span class="fcp-state fcp-state--review" id="fcp-request-state">
            @if ($record->funded_transaction_id) Funds confirmed
            @elseif ($attempt?->status === 'review') Payment needs review
            @elseif (in_array($attempt?->status, ['processing', 'requires_action'], true)) Checking online payment
            @elseif ($attempt?->status === 'failed') Payment failed
            @elseif ($isOnline && $canPayOnline) Awaiting customer payment
            @elseif ($isOnline) Online payment unavailable
            @elseif ($manual && $record->deposit_proof_path) Deposit awaiting review
            @elseif ($manual) Awaiting deposit receipt
            @else Under review
            @endif
        </span>
    </header>

    <div class="fcp-details">
        <section class="card mb-0" aria-labelledby="fcp-parties">
            <div class="card-body">
                <h2 id="fcp-parties">Customer and supplier</h2>
                <dl class="fcp-fields fcp-fields--split mt-4">
                    <div><dt>Customer</dt><dd>{{ $record->client_name }}</dd></div>
                    <div><dt>Customer email</dt><dd>{{ $record->client_email ?: '—' }}</dd></div>
                    <div><dt>Supplier</dt><dd>{{ $record->supplier_name }}</dd></div>
                    <div><dt>Supplier email</dt><dd>{{ $record->supplier_email ?: '—' }}</dd></div>
                    <div><dt>Supplier phone</dt><dd>{{ $record->supplier_phone ?: '—' }}</dd></div>
                    <div><dt>Supplier invoice</dt><dd>{{ $record->invoice_reference }}</dd></div>
                </dl>
                @if ($record->notes)
                    <div class="mt-4 border-top pt-3">
                        <h3>Notes</h3>
                        <p class="fcp-note mt-2 mb-0">{{ $record->notes }}</p>
                    </div>
                @endif
            </div>
        </section>
        <section class="card mb-0" aria-labelledby="fcp-request-summary">
            <div class="card-body">
                <h2 id="fcp-request-summary">Request summary</h2>
                <div class="fcp-total mt-3">
                    <span>Requested amount</span><br>
                    <strong>{{ $record->currency }} {{ number_format($record->amount, 2) }}</strong>
                </div>
                <dl class="fcp-fields fcp-fields--split mt-4">
                    <div><dt>Payment route</dt><dd>{{ $record->route }}</dd></div>
                    <div><dt>Receiving currency</dt><dd>{{ $record->supplier_currency }}</dd></div>
                    <div><dt>Preferred payment method</dt><dd>{{ $methods[$record->payment_method] ?? '—' }}</dd></div>
                </dl>
            </div>
        </section>
    </div>

    @if ($manual)
    <section class="card mt-4" aria-labelledby="fcp-request-receipt">
        <div class="card-body">
            <div class="fcp-header mb-0">
                <div>
                    <h2 id="fcp-request-receipt">Deposit receipt</h2>
                    <p class="fcp-note">{{ $record->deposit_proof_path ? $record->deposit_proof_name : 'The customer has not attached a receipt.' }}</p>
                </div>
                @if ($record->deposit_proof_path)
                    <a href="{{ route('fcp.customer-requests.deposit-proof', $record->id) }}" class="btn btn-outline-secondary">
                        <i class="fas fa-download" aria-hidden="true"></i> Download receipt
                    </a>
                @endif
            </div>
        </div>
    </section>
    @endif
    @if ($record->funded_transaction_id)
        <a href="{{ route('fcp.show', $record->funded_transaction_id) }}" class="btn btn-primary mt-3">Open funded transaction</a>
    @elseif ($canApproveDeposit)
        <form class="card mt-4" method="post" action="{{ route('fcp.customer-requests.approve-deposit', $record->id) }}">
            @csrf
            <input type="hidden" name="quote_token" value="{{ $quote['token'] }}">
            <div class="card-body">
                <h2>Approve customer deposit</h2>
                <dl class="fcp-fields fcp-fields--split my-3">
                    <div><dt>Deposit total including fees</dt><dd><strong>{{ $quote['currency'] }} {{ number_format($quote['total'], 2) }}</strong></dd></div>
                    <div><dt>Supplier receives</dt><dd>{{ $quote['receivingCurrency'] }} {{ number_format($quote['receivingAmount'], 2) }}</dd></div>
                </dl>
                <label for="fcp-deposit-reference">Bank or office receipt reference</label>
                <input id="fcp-deposit-reference" name="deposit_reference" class="form-control" maxlength="160" value="{{ old('deposit_reference') }}" required>
                <label class="d-flex align-items-center my-3" style="gap: 10px">
                    <input type="checkbox" name="confirmed" value="1" required> I verified the full deposit against the bank or office payment records.
                </label>
                <button type="submit" class="btn btn-primary">Approve deposit</button>
            </div>
        </form>
    @elseif ($manual && $record->deposit_proof_path && !$quote)
        <p class="alert alert-warning mt-4">Confirm the branch and exchange rate before approving this deposit.</p>
    @elseif ($manual && $record->deposit_proof_path)
        <p class="alert alert-info mt-4">A staff member with payment approval permission can verify this deposit.</p>
    @elseif ($isOnline)
        <section class="card mt-4"><div class="card-body">
            <div class="fcp-header mb-0">
                <div>
                    <h2>Online payment</h2>
                    @switch($attempt?->status)
                        @case('review')
                            <p>Finance needs to reconcile this payment before the transfer can proceed.</p>
                            @break
                        @case('processing')
                            <p>Payment is being checked. A transaction will appear once the funds are confirmed.</p>
                            @break
                        @case('requires_action')
                            <p>The customer needs to finish card checkout. A transaction will appear once the funds are confirmed.</p>
                            @break
                        @default
                            @if ($canPayOnline)
                                <p>Ask the customer to open this request and select <strong>Pay now</strong>. Once payment is confirmed, it moves to FCP Transactions automatically.</p>
                            @else
                                <p>{{ $quote ? 'Online payment is unavailable for this method or currency.' : 'A confirmed exchange rate is required before the customer can pay.' }}</p>
                            @endif
                    @endswitch
                    @if ($attempt)
                        <p>Payment reference {{ $attempt->provider_reference ?: $attempt->reference }}</p>
                    @endif
                </div>
                <div class="d-flex flex-wrap" style="gap: 8px">
                    @if ($canPromptPayment)
                        <button id="fcp-open-mobile-payment" type="button" class="btn btn-primary">
                            <i class="fas fa-mobile-alt mr-1" aria-hidden="true"></i>
                            <span>{{ in_array($attempt?->status, \Modules\Fcp\Services\FcpOnlinePayments::PENDING, true) ? 'Check payment status' : 'Send mobile money prompt' }}</span>
                        </button>
                    @endif
                    @if ($canPayOnline && !$attempt)
                        <a class="btn btn-outline-secondary" href="https://app.newworldcargo.com/payments/suppliers/FCP-R-{{ $record->id }}">Open customer payment page</a>
                    @endif
                </div>
            </div>
        </div></section>
    @endif
    @if ($canPromptPayment)
        @include('fcp::partials.staff-payment-prompt')
    @endif
</div>
@endsection
