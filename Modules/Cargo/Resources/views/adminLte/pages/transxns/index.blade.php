@php
$user_role = auth()->user()->role;
$admin = 1;
$branch = 3;
$client = 4;
@endphp

@extends('cargo::adminLte.layouts.master')
@section('pageTitle', 'Transactions')
@section('content')

<!-- Tailwind CSS CDN -->
<link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/jquery.dataTables.min.css" />

<!-- Breadcrumb -->
<nav aria-label="breadcrumb" class="mb-4">
    <ol class="flex items-center py-2 px-4 bg-gray-50 rounded-lg shadow-sm text-sm">
        <li class="flex items-center">
            <a href="#" class="text-yellow-400 hover:text-yellow-500 transition-colors">Dashboard</a>
            <svg class="h-4 w-4 mx-2 text-gray-400" fill="currentColor" viewBox="0 0 20 20">
                <path fill-rule="evenodd" d="M7.293 14.707a1 1 0 010-1.414L10.586 10 7.293 6.707a1 1 0 011.414-1.414l4 4a1 1 0 010 1.414l-4 4a1 1 0 01-1.414 0z" clip-rule="evenodd" />
            </svg>
        </li>
        <li class="text-gray-700 font-medium" aria-current="page">Transactions</li>
    </ol>
</nav>
<div class="d-flex justify-content-end mb-4">
    @include('adminLte.components.operational-scope-filter', [
        'scopeFilterAction' => route('transxn.index'),
        'scopeFilterClearUrl' => route('transxn.index', ['shipment_service' => $shipmentService, 'payment_channel' => $channel, 'reconciliation' => $check]),
        'scopeFilterHidden' => ['shipment_service' => $shipmentService, 'payment_channel' => $channel, 'reconciliation' => $check],
        'scopeFilterSelfLabel' => 'Only my transactions',
    ])
</div>
<form method="get" action="{{ route('transxn.index') }}" class="d-flex flex-wrap gap-3 align-items-end mb-4">
    @foreach(request()->only(['branch_id', 'user_id', 'scope']) as $field => $value)
        @if(is_scalar($value))
            <input type="hidden" name="{{ $field }}" value="{{ $value }}">
        @endif
    @endforeach
    @foreach([
        ['shipment_service', 'Shipment service', 'All services', \App\Services\ShipmentServiceGroup::LABELS, $shipmentService],
        ['payment_channel', 'Payment channel', 'All channels', \App\Services\PaymentReconciliation::CHANNELS, $channel],
        ['reconciliation', 'Reconciliation', 'All transactions', \App\Services\PaymentReconciliation::CHECKS, $check],
    ] as [$field, $title, $all, $options, $current])
        <label class="mb-0">
            <small class="d-block text-muted mb-1">{{ $title }}</small>
            <select class="form-select form-select-sm" name="{{ $field }}">
                <option value="">{{ $all }}</option>
                @foreach($options as $key => $label)
                    <option value="{{ $key }}" {{ $current === $key ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select>
        </label>
    @endforeach
    <button class="btn btn-sm btn-primary" type="submit">Apply</button>
    @if($shipmentService || $channel || $check)
        <a class="btn btn-sm btn-light" href="{{ route('transxn.index', request()->only(['branch_id','user_id','scope'])) }}">Clear filters</a>
    @endif
</form>
@if($check)
    <p class="small text-muted mb-3">Totals cover settled payments and refunds on matching invoices. Each Lipila attempt appears in the receipt history.</p>
@endif
<!-- Transaction Summary Cards -->
<div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-6 gap-4 mb-6">
    @can('view-total-to-date-transactions')
    <div class="bg-white border-l-4 border-yellow-400 shadow rounded-lg p-4">
        <div class="text-sm text-gray-500">Total To Date</div>
        <div class="text-lg font-bold text-gray-800">{{ currency_symbol_for($branchCurrency ?? 'ZMW') }}{{ number_format($totals['todate'], 2) }}</div>
    </div>
    @endcan
    @can('view-total-today-transactions')
    <div class="bg-white border-l-4 border-green-400 shadow rounded-lg p-4">
        <div class="text-sm text-gray-500">Today</div>
        <div class="text-lg font-bold text-gray-800">{{ currency_symbol_for($branchCurrency ?? 'ZMW') }}{{ number_format($totals['today'], 2) }}</div>
    </div>
    @endcan
    @can('view-total-yesterday-transactions')
    <div class="bg-white border-l-4 border-blue-400 shadow rounded-lg p-4">
        <div class="text-sm text-gray-500">Yesterday</div>
        <div class="text-lg font-bold text-gray-800">{{ currency_symbol_for($branchCurrency ?? 'ZMW') }}{{ number_format($totals['yesterday'], 2) }}</div>
    </div>
    @endcan
    @can('view-total-this-week-transactions')
    <div class="bg-white border-l-4 border-purple-400 shadow rounded-lg p-4">
        <div class="text-sm text-gray-500">This Week</div>
        <div class="text-lg font-bold text-gray-800">{{ currency_symbol_for($branchCurrency ?? 'ZMW') }}{{ number_format($totals['this_week'], 2) }}</div>
    </div>
    @endcan
    @can('view-total-this-month-transactions')
    <div class="bg-white border-l-4 border-red-400 shadow rounded-lg p-4">
        <div class="text-sm text-gray-500">This Month</div>
        <div class="text-lg font-bold text-gray-800">{{ currency_symbol_for($branchCurrency ?? 'ZMW') }}{{ number_format($totals['this_month'], 2) }}</div>
    </div>
    @endcan
    <!-- Refunded Transaction Totals -->
    <div class="bg-white border-l-4 border-red-500 shadow rounded-lg p-4">
        <div class="text-sm text-gray-500">Refunded To Date</div>
        <div class="text-lg font-bold text-gray-800">{{ currency_symbol_for($branchCurrency ?? 'ZMW') }}{{ number_format($refundedTotals['todate'], 2) }}</div>
    </div>
</div>

<!-- Additional Refunded and Net Statistics -->
<div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-5 gap-4 mb-6">
    <div class="bg-white border-l-4 border-red-400 shadow rounded-lg p-4">
        <div class="text-sm text-gray-500">Refunded Today</div>
        <div class="text-lg font-bold text-gray-800">{{ currency_symbol_for($branchCurrency ?? 'ZMW') }}{{ number_format($refundedTotals['today'], 2) }}</div>
    </div>
    
    <div class="bg-white border-l-4 border-red-300 shadow rounded-lg p-4">
        <div class="text-sm text-gray-500">Refunded Yesterday</div>
        <div class="text-lg font-bold text-gray-800">{{ currency_symbol_for($branchCurrency ?? 'ZMW') }}{{ number_format($refundedTotals['yesterday'], 2) }}</div>
    </div>
    
    <div class="bg-white border-l-4 border-red-600 shadow rounded-lg p-4">
        <div class="text-sm text-gray-500">Refunded This Week</div>
        <div class="text-lg font-bold text-gray-800">{{ currency_symbol_for($branchCurrency ?? 'ZMW') }}{{ number_format($refundedTotals['this_week'], 2) }}</div>
    </div>
    
    <div class="bg-white border-l-4 border-red-700 shadow rounded-lg p-4">
        <div class="text-sm text-gray-500">Refunded This Month</div>
        <div class="text-lg font-bold text-gray-800">{{ currency_symbol_for($branchCurrency ?? 'ZMW') }}{{ number_format($refundedTotals['this_month'], 2) }}</div>
    </div>
    
    <div class="bg-white border-l-4 border-indigo-600 shadow rounded-lg p-4">
        <div class="text-sm text-gray-500">Net Total</div>
        <div class="text-lg font-bold text-gray-800">{{ currency_symbol_for($branchCurrency ?? 'ZMW') }}{{ number_format($totals['todate'] - $refundedTotals['todate'], 2) }}</div>
    </div>
</div>

<!-- Transactions Table Card -->
<div class="bg-white shadow-md rounded-xl overflow-hidden border border-gray-100">
    <div class="bg-gradient-to-r from-yellow-50 to-gray-50 border-b px-6 py-4 flex items-center justify-between">
        <h2 class="text-lg font-bold text-gray-800">Recent Transactions</h2>
    </div>

    <div class="p-4 overflow-x-auto">
        <table id="transactionsTable" class="min-w-full table-auto text-sm text-left">
            <thead class="bg-gray-100 text-gray-600 uppercase text-xs">
                <tr>
                    <th class="px-4 py-2">#</th>
                    <th class="px-4 py-2">Transaction ID</th>
                    <th class="px-4 py-2">Receipt No.</th>
                    <th class="px-4 py-2">Shipment Code.</th>
                    <th class="px-4 py-2">Client</th>
                    <th class="px-4 py-2">Client Phone</th>
                    <th class="px-4 py-2">Collected At</th>
                    <th class="px-4 py-2">Processed By</th>
                    <th class="px-4 py-2">Amount</th>
                    <th class="px-4 py-2">Status</th>
                    <th class="px-4 py-2">Created At</th>
                </tr>
            </thead>
            <tbody class="bg-white divide-y divide-gray-200">
                @foreach ($transactions as $index => $txn)
                <tr>
                    <td class="px-4 py-2">{{ $index + 1 }}</td>
                    <td class="px-4 py-2 font-medium text-gray-800">{{ $txn->id }}</td>
                    <td class="px-4 py-2 font-medium text-gray-800">{{ $txn->receipt_number }}
                        <small class="block text-gray-500">{{ \App\Services\PaymentReconciliation::CHANNELS[$txn->payment_channel] }}</small>
                        @if(isset($attempts[$txn->id]))
                            @if($attempts[$txn->id]->contains('status', 'Needs review'))
                                <small class="block text-red-700">Review before taking payment</small>
                            @elseif($attempts[$txn->id]->contains('status', 'Pending'))
                                <small class="block text-yellow-700">Awaiting confirmation</small>
                            @endif
                            <details class="mt-1 text-xs">
                                <summary class="cursor-pointer text-blue-700">Lipila history ({{ $attempts[$txn->id]->count() }})</summary>
                                @foreach($attempts[$txn->id] as $attempt)
                                    <div class="border-top py-2">
                                        <strong>{{ $attempt['status'] }}</strong> · {{ $attempt['method'] }} · {{ $attempt['amount'] }}
                                        <div>{{ $attempt['created'] }}</div>
                                        <div class="text-break">{{ $attempt['reference'] }}</div>
                                        @if($attempt['checked'])<div>Last checked {{ $attempt['checked'] }}</div>@endif
                                        @if($attempt['cash_override'])<div>Cash override authorized</div>@endif
                                        @if($attempt['superseded'])<div>Replaced by a later attempt</div>@endif
                                    </div>
                                @endforeach
                            </details>
                        @endif
                    </td>
                    <td class="px-4 py-2 font-medium text-gray-800">{{ $txn->shipment?->code }}
                        <small class="block text-gray-500">{{ \App\Services\ShipmentServiceGroup::LABELS[$txn->shipment_service] }}</small>
                    </td>
                    <td class="px-4 py-2">{{ $txn?->shipment?->client?->name ?? 'N/A' }}</td>
                    <td class="px-4 py-2">{{ $txn?->shipment?->client_phone ?? 'Not placed' }}</td>
                    <td class="px-4 py-2">{{ $txn->collectionBranch?->name ?? $txn->shipment?->branch?->name ?? 'Legacy / unassigned' }}</td>
                    <td class="px-4 py-2">{{ $txn->cashier?->name ?? 'Legacy / unassigned' }}</td>
                    <td class="px-4 py-2 text-green-600 font-semibold">{{ currency_symbol_for($txn->display_currency ?? $branchCurrency ?? 'ZMW') }}{{ number_format($txn->display_total, 2) }} {{ $txn->display_currency ?? $branchCurrency ?? 'ZMW' }}</td>
                    <td class="px-4 py-2">
                        @if($txn->isVoidedDuplicate())
                            <span class="text-xs px-2 py-1 rounded-full bg-gray-200 text-gray-700">Voided duplicate</span>
                        @elseif($txn->isRefunded())
                            <span class="text-xs px-2 py-1 rounded-full bg-red-100 text-red-700">Refunded</span>
                        @elseif($txn->isRefundRequested())
                            <span class="text-xs px-2 py-1 rounded-full bg-yellow-100 text-yellow-700">Refund Requested</span>
                        @elseif($txn->isPartiallyRefunded())
                            <span class="text-xs px-2 py-1 rounded-full bg-orange-100 text-orange-700">Partially Refunded</span>
                        @elseif($txn->isCompleted())
                            <span class="text-xs px-2 py-1 rounded-full bg-green-100 text-green-700">Completed</span>
                        @else
                            <span class="text-xs px-2 py-1 rounded-full bg-gray-100 text-gray-700">{{ ucfirst(str_replace('_', ' ', $txn->status)) }}</span>
                            @if($txn->shipment?->paid)<small class="block text-gray-500">Shipment paid</small>@endif
                        @endif
                    </td>
                    <td class="px-4 py-2">{{ $txn->created_at->format('d M Y') }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

<!-- DataTables JS -->
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script>
    $(document).ready(function () {
        $('#transactionsTable').DataTable({
            "language": {"emptyTable": "No transactions found."},
            "order": [[0, "desc"]]
        });
    });
</script>

@endsection
