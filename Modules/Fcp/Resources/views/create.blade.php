@extends('cargo::adminLte.layouts.master')
@section('pageTitle', 'New FCP transaction')
@section('content')
<div class="fcp">
    @include('fcp::style')
    @include('fcp::partials.transfer-style')
    <a class="fcp-back-link" href="{{ route('fcp.index') }}"><i class="fas fa-arrow-left" aria-hidden="true"></i> Transactions</a>
    <header class="fcp-header"><h1>New supplier payment</h1></header>

    @php
        $canAddCustomer = (int) auth()->user()->role === \App\Models\User::ADMIN || auth()->user()->can('create-customers');
        $currencyNames = ['ZMW' => 'Zambian kwacha', 'USD' => 'US dollar', 'CNY' => 'Chinese yuan', 'AED' => 'UAE dirham', 'EUR' => 'Euro', 'GBP' => 'British pound', 'ZAR' => 'South African rand'];
        $currencyFlags = [
            'AED' => 'ae', 'AUD' => 'au', 'BDT' => 'bd', 'BRL' => 'br', 'CAD' => 'ca', 'CHF' => 'ch',
            'CNY' => 'cn', 'CZK' => 'cz', 'DKK' => 'dk', 'EUR' => 'eu', 'GBP' => 'gb', 'HKD' => 'hk',
            'HUF' => 'hu', 'ILS' => 'il', 'INR' => 'in', 'JPY' => 'jp', 'MXN' => 'mx', 'MYR' => 'my',
            'NOK' => 'no', 'NZD' => 'nz', 'PHP' => 'ph', 'PLN' => 'pl', 'RUB' => 'ru', 'SEK' => 'se',
            'SGD' => 'sg', 'THB' => 'th', 'USD' => 'us', 'ZAR' => 'za', 'ZMW' => 'zm', 'ZWG' => 'zw',
        ];
        $flagUrl = fn ($code) => isset($currencyFlags[$code])
            ? asset('assets/lte/plugins/flag-icon-css/flags/4x3/' . $currencyFlags[$code] . '.svg')
            : null;
        $routes = ['China' => 'CNY', 'Dubai' => 'AED'];
        $selectedRoute = old('route', 'China');
        $defaultReceive = $routes[$selectedRoute] ?? 'CNY';
    @endphp
    @if ($errors->any())
        <div class="alert alert-danger" role="alert">
            <ul class="m-0 pl-3">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    <form method="post" action="{{ route('fcp.store') }}" id="fcp-form" novalidate>
        @csrf
        <input type="hidden" name="request_key" value="{{ old('request_key', $requestKey) }}">
        <input type="hidden" name="settings_version" value="{{ $settings->version }}">
        <input type="hidden" name="expected_rate" id="expected_rate">
        <input type="hidden" name="amount_basis" value="{{ old('amount_basis', 'receive') === 'send' ? 'send' : 'receive' }}">
        <div class="fcp-transfer-layout">
            <section class="card fcp-transfer-panel mb-0" data-stage="transfer" aria-labelledby="fcp-transfer-heading">
                <div class="card-body">
                    <h2 id="fcp-transfer-heading" tabindex="-1">International transfer</h2>
                    <div class="fcp-exchange-row mt-3">
                        <div class="fcp-exchange-amount">
                            <label for="amount">You send</label>
                            <input id="amount" name="amount" inputmode="decimal" placeholder="0.00" maxlength="13" value="{{ old('amount') }}">
                            <p class="fcp-payout-equivalent">Before the handling fee</p>
                        </div>
                        <div class="fcp-exchange-currency">
                            <div class="fcp-currency-picker">
                                <img class="fcp-flag" data-currency-flag alt="" hidden>
                                <select id="currency" name="currency" class="form-control" aria-label="Sending currency" required>
                                    @foreach ($currencies as $code)
                                        <option value="{{ $code }}" data-flag="{{ $flagUrl($code) }}" @if(old('currency', 'ZMW') === $code) selected @endif>{{ $code }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <small data-currency-name="currency"></small>
                        </div>
                    </div>
                    <p class="fcp-exchange-rate" id="fx-feedback" role="status"></p>
                    <div class="fcp-exchange-row">
                        <div class="fcp-exchange-amount">
                            <label for="receiving_amount">Supplier receives</label>
                            <input id="receiving_amount" name="receiving_amount" inputmode="decimal" placeholder="0.00" maxlength="13" value="{{ old('receiving_amount') }}" aria-describedby="fcp-payout-zmw">
                            <p class="fcp-payout-equivalent" id="fcp-payout-zmw" hidden></p>
                        </div>
                        <div class="fcp-exchange-currency">
                            <div class="fcp-currency-picker">
                                <img class="fcp-flag" data-currency-flag alt="" hidden>
                                <select id="supplier_currency" name="supplier_currency" class="form-control" aria-label="Receiving currency" required>
                                    @foreach ($currencies as $code)
                                        <option value="{{ $code }}" data-flag="{{ $flagUrl($code) }}" @if(old('supplier_currency', $currencies->contains($defaultReceive) ? $defaultReceive : 'USD') === $code) selected @endif>{{ $code }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <small data-currency-name="supplier_currency"></small>
                        </div>
                    </div>
                    @if ($canOverrideFee)
                        <fieldset class="mt-4">
                            <legend class="h6">Handling fee for this transaction</legend>
                            <div class="fcp-grid">
                                <div>
                                    <label for="fee_percent">Handling fee (%)</label>
                                    <input id="fee_percent" name="fee_percent" class="form-control" inputmode="decimal"
                                        maxlength="6" placeholder="{{ $settings->fee_bps / 100 }}" value="{{ old('fee_percent') }}"
                                        aria-describedby="fee-percent-hint">
                                    <small id="fee-percent-hint" class="fcp-muted">Leave blank to use {{ $settings->fee_bps / 100 }}%.</small>
                                </div>
                                <div>
                                    <label for="fee_reason">Reason for changing the fee</label>
                                    <input id="fee_reason" name="fee_reason" class="form-control" maxlength="500" value="{{ old('fee_reason') }}">
                                </div>
                            </div>
                        </fieldset>
                    @endif
                    <fieldset class="mt-4">
                        <legend class="h6">Payment route</legend>
                        <div class="fcp-route-cards">
                            @foreach ($routes as $label => $code)
                                <label>
                                    <input type="radio" name="route" value="{{ $label }}" data-receiving="{{ $code }}" @if($selectedRoute === $label) checked @endif required>
                                    <img class="fcp-flag" src="{{ $flagUrl($code) }}" alt="">
                                    {{ $label }}
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                </div>
            </section>

            <section class="card fcp-transfer-panel mb-0" data-stage="details" aria-labelledby="fcp-details-heading" hidden>
                <div class="card-body">
                    <h2 id="fcp-details-heading" tabindex="-1">Client and supplier</h2>
                    <div class="fcp-grid mt-3">
                        <div class="fcp-stage-wide">
                            <label for="branch_id">Branch</label>
                            <select id="branch_id" name="branch_id" class="form-control" required>
                                @foreach ($branches as $branch)
                                    <option value="{{ $branch->id }}" @if((string) old('branch_id') === (string) $branch->id) selected @endif>{{ $branch->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="fcp-stage-wide">
                            @include('fcp::partials.contact-field', ['type' => 'client', 'label' => 'Name of client', 'placeholder' => 'Search by name, email or phone', 'addLabel' => 'Add client', 'canAdd' => $canAddCustomer])
                        </div>
                        <div class="fcp-stage-wide">
                            @include('fcp::partials.contact-field', ['type' => 'supplier', 'label' => 'Receiver / supplier name', 'placeholder' => 'Search suppliers across branches', 'addLabel' => 'Add supplier', 'canAdd' => true])
                        </div>
                        <div>
                            <label for="supplier_phone">Supplier phone with country code</label>
                            <input id="supplier_phone" name="supplier_phone" type="tel" class="form-control" maxlength="32" value="{{ old('supplier_phone') }}" placeholder="+86 138 0013 8000" required>
                        </div>
                        <div>
                            <label for="supplier_email">Supplier email (optional)</label>
                            <input id="supplier_email" name="supplier_email" type="email" class="form-control" maxlength="254" value="{{ old('supplier_email') }}">
                        </div>
                        <div>
                            <label for="invoice_reference">Supplier invoice reference (optional)</label>
                            <input id="invoice_reference" name="invoice_reference" class="form-control" maxlength="100" value="{{ old('invoice_reference') }}">
                        </div>
                        <div>
                            <label for="notes">Notes (optional)</label>
                            <textarea id="notes" name="notes" class="form-control" maxlength="2000">{{ old('notes') }}</textarea>
                        </div>
                    </div>
                </div>
            </section>

            <section class="card fcp-transfer-panel mb-0" data-stage="review" aria-labelledby="fcp-review-heading" hidden>
                <div class="card-body">
                    <h2 id="fcp-review-heading" tabindex="-1">Review transaction</h2>
                    <dl class="fcp-fields fcp-fields--split mt-3">
                        @foreach (['branch_id' => 'Branch', 'client_name' => 'Client', 'supplier_name' => 'Supplier', 'supplier_phone' => 'Supplier phone', 'supplier_email' => 'Supplier email', 'route' => 'Payment route', 'invoice_reference' => 'Supplier invoice', 'receives' => 'Supplier receives', 'notes' => 'Notes'] as $field => $label)
                            <div><dt>{{ $label }}</dt><dd data-review="{{ $field }}"></dd></div>
                        @endforeach
                    </dl>
                    <p class="fcp-muted mb-0">The transaction stays pending until staff confirm the supplier received the full amount.</p>
                </div>
            </section>

            <aside class="card fcp-transfer-panel mb-0" aria-labelledby="fcp-bill-heading">
                <div class="card-body">
                    <h2 id="fcp-bill-heading">Estimated bill</h2>
                    <dl class="fcp-bill mt-3">
                        <div><dt>Transfer amount</dt><dd id="transfer-amount">—</dd></div>
                        <div><dt id="handling-fee-label">Handling fee ({{ $settings->fee_bps / 100 }}%)</dt><dd id="handling-fee">—</dd></div>
                        <div class="fcp-bill-total">
                            <dt>Total to collect</dt>
                            <dd>
                                <span id="total-funds">—</span>
                                <small class="d-block fcp-total-equivalent" id="fcp-total-usd" hidden></small>
                                <small class="d-block fcp-total-equivalent" id="fcp-total-zmw" hidden></small>
                            </dd>
                        </div>
                    </dl>
                    <div class="fcp-transfer-actions">
                        <button type="button" class="btn btn-outline-secondary" data-transfer-back hidden>Back</button>
                        <button type="button" class="btn btn-primary" data-transfer-next>Continue to supplier</button>
                        <button type="submit" class="btn btn-primary" hidden>Save transaction</button>
                    </div>
                </div>
            </aside>
        </div>
    </form>
    @include('fcp::partials.contact-dialogs')
</div>
@include('fcp::partials.contact-search')
@include('fcp::partials.transfer-wizard')
@endsection
