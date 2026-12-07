@extends('cargo::adminLte.layouts.master')
@section('pageTitle', 'FCP Payments')
@section('content')
<div class="fcp">
    @include('fcp::style')
    <header class="fcp-header">
        <div>
            <h1>Supplier payments</h1>
            <p>Track transactions and confirm receipt by suppliers in China and Dubai.</p>
        </div>
        <div class="fcp-actions">
            @if ($ledger->canEditExchangeRates(auth()->user()) && $settings)
                <a class="btn btn-outline-secondary" href="#fcp-exchange-rates">Exchange rates</a>
            @endif
            @if ($ledger->allowed(auth()->user(), 'export'))
                <a class="btn btn-outline-secondary" href="{{ route('fcp.export', request()->except('page')) }}">
                    <i class="fas fa-download" aria-hidden="true"></i> Download Excel
                </a>
            @endif
            @if ($ledger->allowed(auth()->user(), 'create'))
                <a class="btn btn-primary" href="{{ route('fcp.create') }}">
                    <i class="fas fa-plus" aria-hidden="true"></i> New transaction
                </a>
            @endif
        </div>
    </header>
    @include('fcp::partials.workspace-nav', ['active' => 'transactions'])

    <section class="card mb-4" aria-label="Transaction filters">
        <div class="card-body">
            @include('fcp::partials.route-filters', ['routeName' => 'fcp.index'])
            <form method="get" action="{{ route('fcp.index') }}" class="fcp-filters mt-3">
                @if (request()->filled('route'))
                    <input type="hidden" name="route" value="{{ request('route') }}">
                @endif
                <div class="fcp-search">
                    <label for="fcp-search">Search</label>
                    <input id="fcp-search" name="q" class="form-control" placeholder="Client, supplier or reference" value="{{ request('q') }}" maxlength="100">
                </div>
                <div>
                    <label for="fcp-status">Status</label>
                    <select id="fcp-status" name="status" class="form-control">
                        @foreach (['' => 'All statuses', 'pending' => 'Pending', 'paid' => 'Paid'] as $value => $label)
                            <option value="{{ $value }}" @if (request('status', '') === $value) selected @endif>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="fcp-currency">Currency</label>
                    <select id="fcp-currency" name="currency" class="form-control">
                        <option value="">All currencies</option>
                        @foreach ($currencies as $currency)
                            <option value="{{ $currency }}" @if (request('currency') === $currency) selected @endif>{{ $currency }}</option>
                        @endforeach
                        @if (request()->filled('currency') && !$currencies->contains(request('currency')))
                            <option selected value="{{ request('currency') }}">{{ request('currency') }}</option>
                        @endif
                    </select>
                </div>
                <div><label for="fcp-from">From</label><input type="date" id="fcp-from" name="from" class="form-control" value="{{ request('from') }}"></div>
                <div><label for="fcp-until">Until</label><input type="date" id="fcp-until" name="until" class="form-control" value="{{ request('until') }}"></div>
                <div class="fcp-actions">
                    <button class="btn btn-primary" type="submit">Apply filters</button>
                    <a class="btn btn-outline-secondary" href="{{ route('fcp.index') }}">Clear</a>
                </div>
            </form>
        </div>
    </section>

    <section class="card" aria-labelledby="fcp-transactions-heading">
        <header class="fcp-list-head">
            <div>
                <h2 id="fcp-transactions-heading">Transactions</h2>
                <p>{{ number_format($records->total()) }} {{ \Illuminate\Support\Str::plural('transaction', $records->total()) }}</p>
            </div>
        </header>
        @if ($records->count())
            <div class="table-responsive">
                <table class="fcp-ledger" role="table">
                    <caption class="sr-only">Supplier payment transactions</caption>
                    <thead role="rowgroup">
                        <tr role="row">
                            <th scope="col" role="columnheader">Reference</th>
                            <th scope="col" role="columnheader">Client / Supplier</th>
                            <th scope="col" role="columnheader">Route</th>
                            <th scope="col" role="columnheader" class="fcp-money">Amount</th>
                            <th scope="col" role="columnheader" class="fcp-money">Handling fee</th>
                            <th scope="col" role="columnheader" class="fcp-money">Total funds</th>
                            <th scope="col" role="columnheader">Status</th>
                            <th scope="col" role="columnheader"><span class="sr-only">Action</span></th>
                        </tr>
                    </thead>
                    <tbody role="rowgroup">
                        @foreach ($records as $row)
                            <tr role="row">
                                <td role="cell" data-label="Reference">
                                    <a href="{{ route('fcp.show', $row->id) }}">{{ $ledger::transactionReference($row) }}</a>
                                    <small>{{ \Illuminate\Support\Carbon::parse($row->created_at)->format('d M Y, H:i') }}</small>
                                </td>
                                <td role="cell" data-label="Client / Supplier"><strong>{{ $row->client_name }}</strong><small>{{ $row->supplier_name }}</small></td>
                                <td role="cell" data-label="Route">{{ $row->route }}</td>
                                <td role="cell" data-label="Amount" class="fcp-money">{{ $row->currency }} {{ number_format($row->amount, 2) }}</td>
                                <td role="cell" data-label="Handling fee" class="fcp-money">{{ $row->currency }} {{ number_format($row->handling_fee, 2) }}<small>{{ $row->fee_bps / 100 }}%</small></td>
                                <td role="cell" data-label="Total funds" class="fcp-money"><strong>{{ $row->currency }} {{ number_format($row->total_funds, 2) }}</strong></td>
                                <td role="cell" data-label="Status">
                                    <span class="fcp-state fcp-state--{{ $row->status === 'paid' ? 'paid' : 'pending' }}">{{ $row->status === 'paid' ? 'Paid' : 'Pending' }}</span>
                                    @if ($row->funded_at && $row->status !== 'paid')
                                        <small>Customer funds confirmed</small>
                                    @endif
                                </td>
                                <td role="cell" class="fcp-row-action-cell">
                                    <div class="fcp-actions">
                                        <a class="btn btn-outline-secondary btn-sm fcp-row-action" href="{{ route('fcp.show', $row->id) }}"
                                            aria-label="View transaction {{ $ledger::transactionReference($row) }}">View</a>
                                        @include('fcp::partials.transaction-actions', ['transaction' => $row])
                                        @if ($row->status === 'paid' && $row->received_at)
                                            <a class="btn btn-outline-secondary btn-sm fcp-row-action" href="{{ route('fcp.receipt', [$row->id, $row->version]) }}"
                                                aria-label="Receipt for {{ $ledger::transactionReference($row) }}"><i class="fas fa-receipt" aria-hidden="true"></i> Receipt</a>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="fcp-empty">
                <h3>{{ request()->anyFilled(['q', 'route', 'status', 'currency', 'from', 'until']) ? 'No transactions match these filters.' : 'No transactions yet.' }}</h3>
                <p>Supplier transactions will appear here once recorded.</p>
            </div>
        @endif
        @include('fcp::partials.pagination')
    </section>

    @if ($summary->isNotEmpty())
        <section class="card mt-4" aria-labelledby="fcp-currency-totals">
            <div class="card-body">
                <h2 id="fcp-currency-totals">Totals by currency</h2>
                <p class="fcp-muted mt-1">Totals reflect the current filters. Paid indicates full supplier receipt.</p>
                <div class="fcp-summary">
                    @foreach ($summary as $sum)
                        <div>
                            <strong>{{ $sum->currency }} · {{ $sum->count }} {{ \Illuminate\Support\Str::plural('transaction', $sum->count) }}</strong>
                            <dl>
                                <div><dt>Amount</dt><dd>{{ number_format($sum->amount, 2) }}</dd></div>
                                <div><dt>Handling fees</dt><dd>{{ number_format($sum->fee, 2) }}</dd></div>
                                <div><dt>Total funds</dt><dd><strong>{{ number_format($sum->total, 2) }}</strong></dd></div>
                            </dl>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    @if ($ledger->allowed(auth()->user(), 'supervise') && $settings)
        <details class="card mt-4" @if ($errors->hasAny(['fee_percent', 'reason', 'version'])) open @endif>
            <summary>Default handling fee · {{ $settings->fee_bps / 100 }}%</summary>
            <form method="post" action="{{ route('fcp.settings') }}" class="card-body pt-0">
                @csrf
                <input type="hidden" name="version" value="{{ $settings->version }}">
                <p class="fcp-muted">This fee applies to new transactions and website estimates.</p>
                <div class="fcp-grid">
                    <div>
                        <label for="default-fee">Handling fee (%)</label>
                        <input id="default-fee" type="number" name="fee_percent" class="form-control" min="0" max="100" step="0.01" value="{{ old('fee_percent', $settings->fee_bps / 100) }}" required>
                    </div>
                    <div>
                        <label for="default-reason">Reason for change</label>
                        <input id="default-reason" name="reason" class="form-control" minlength="5" maxlength="500" value="{{ old('reason') }}" required>
                    </div>
                </div>
                <button class="btn btn-primary mt-3" type="submit">Update default fee</button>
            </form>
        </details>
    @endif
    @if ($ledger->canEditExchangeRates(auth()->user()) && $settings)
        <section class="card mt-4" id="fcp-exchange-rates" aria-labelledby="fcp-rate-title">
            @include('fcp::partials.exchange-rates', ['inDialog' => false, 'formClass' => 'card-body', 'formId' => 'fcp-rate', 'canEditFcpRates' => true])
        </section>
    @endif
</div>
@endsection
