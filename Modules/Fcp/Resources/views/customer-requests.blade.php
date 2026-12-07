@extends('cargo::adminLte.layouts.master')
@section('pageTitle', 'Supplier payment requests')
@section('content')
<div class="fcp">
    @include('fcp::style')
    <header class="fcp-header">
        <div>
            <h1>Customer requests</h1>
            <p>Review supplier payment enquiries and any deposit receipts customers sent.</p>
        </div>
    </header>
    @include('fcp::partials.workspace-nav', ['active' => 'requests'])

    <section class="card mb-4" aria-label="Customer request filters">
        <div class="card-body">
            @include('fcp::partials.route-filters', ['routeName' => 'fcp.customer-requests'])
            <form method="get" action="{{ route('fcp.customer-requests') }}" class="fcp-filters mt-3">
                @if (request()->filled('route'))
                    <input type="hidden" name="route" value="{{ request('route') }}">
                @endif
                <div class="fcp-search">
                    <label for="fcp-request-search">Search</label>
                    <input id="fcp-request-search" name="q" class="form-control" placeholder="Customer, supplier, invoice or reference" value="{{ request('q') }}" maxlength="100">
                </div>
                <div>
                    <label for="fcp-request-method">Payment method</label>
                    <select id="fcp-request-method" name="method" class="form-control fcp-filter-select">
                        <option value="">All methods</option>
                        @foreach (['office_cash' => 'Cash at office', 'atm_deposit' => 'Bank deposit', 'card' => 'Card', 'mobile_money' => 'Mobile money'] as $value => $label)
                            <option value="{{ $value }}" @if (request('method') === $value) selected @endif>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="fcp-request-receipt">Deposit receipt</label>
                    <select id="fcp-request-receipt" name="receipt" class="form-control fcp-filter-select">
                        @foreach (['' => 'Any receipt', 'attached' => 'Attached', 'missing' => 'No receipt'] as $value => $label)
                            <option value="{{ $value }}" @if (request('receipt', '') === $value) selected @endif>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="fcp-actions">
                    <button type="submit" class="btn btn-primary">Apply filters</button>
                    <a href="{{ route('fcp.customer-requests') }}" class="btn btn-outline-secondary">Clear</a>
                </div>
            </form>
        </div>
    </section>

    <section class="card" aria-labelledby="fcp-requests-heading">
        <header class="fcp-list-head">
            <div>
                <h2 id="fcp-requests-heading">Supplier payment requests</h2>
                <p>{{ number_format($records->total()) }} {{ \Illuminate\Support\Str::plural('request', $records->total()) }}</p>
            </div>
        </header>
        @if ($records->count())
            <div class="table-responsive">
                <table class="fcp-ledger" role="table">
                    <caption class="sr-only">Customer supplier payment requests</caption>
                    <thead role="rowgroup">
                        <tr role="row">
                            <th scope="col" role="columnheader">Reference</th>
                            <th scope="col" role="columnheader">Customer</th>
                            <th scope="col" role="columnheader">Supplier</th>
                            <th scope="col" role="columnheader">Route</th>
                            <th scope="col" role="columnheader" class="fcp-money">Requested amount</th>
                            <th scope="col" role="columnheader">Payment method</th>
                            <th scope="col" role="columnheader">Receipt</th>
                            <th scope="col" role="columnheader"><span class="sr-only">Action</span></th>
                        </tr>
                    </thead>
                    <tbody role="rowgroup">
                        @foreach ($records as $record)
                            <tr role="row">
                                <td role="cell" data-label="Reference">
                                    <a href="{{ route('fcp.customer-requests.show', $record->id) }}">FCP-R-{{ $record->id }}</a>
                                    <small>{{ \Illuminate\Support\Carbon::parse($record->created_at)->format('d M Y, H:i') }}</small>
                                </td>
                                <td role="cell" data-label="Customer"><strong>{{ $record->client_name }}</strong><small>{{ $record->client_email ?: '—' }}</small></td>
                                <td role="cell" data-label="Supplier"><strong>{{ $record->supplier_name }}</strong><small>{{ $record->invoice_reference }}</small></td>
                                <td role="cell" data-label="Route">{{ $record->route }}<small>Receives {{ $record->supplier_currency }}</small></td>
                                <td role="cell" data-label="Requested amount" class="fcp-money"><strong>{{ $record->currency }} {{ number_format($record->amount, 2) }}</strong></td>
                                <td role="cell" data-label="Payment method">{{ $methods[$record->payment_method] ?? '—' }}</td>
                                <td role="cell" data-label="Receipt">
                                    @if ($record->deposit_proof_path)
                                        <span class="fcp-state fcp-state--receipt"><i class="fas fa-paperclip" aria-hidden="true"></i> Attached</span>
                                    @else
                                        <span class="fcp-muted">—</span>
                                    @endif
                                </td>
                                <td role="cell" class="fcp-row-action-cell">
                                    <a href="{{ route('fcp.customer-requests.show', $record->id) }}" class="btn btn-outline-secondary btn-sm fcp-row-action"
                                        aria-label="Review request FCP-R-{{ $record->id }}">Review <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="fcp-empty">
                <h3>{{ request()->anyFilled(['q', 'route', 'method', 'receipt']) ? 'No requests match these filters.' : 'No customer requests yet.' }}</h3>
                <p>Requests from the customer portal will appear here.</p>
            </div>
        @endif
        @include('fcp::partials.pagination')
    </section>
</div>
@endsection
