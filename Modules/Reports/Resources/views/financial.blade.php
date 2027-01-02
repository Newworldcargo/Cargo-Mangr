@extends('cargo::adminLte.layouts.master')
@section('pageTitle', 'Financial overview')
@section('content')
@include('reports::style')
@php
    $money = static fn ($value) => number_format($value / 100, 2);
    $metrics = [
        ['Net collections', $report['currencies']['ZMW']['net'], 'coins'],
        ['Net operator fees', $report['fees'], 'wallet'],
        ['Net commissions', $report['commissions'], 'users'],
        ['Recorded contribution', $report['contribution'], 'calculator'],
    ];
@endphp
<div class="container-fluid operational-report">
    <a class="d-inline-block mb-3" href="{{ route('reports.index') }}"><i class="fas fa-arrow-left mr-1" aria-hidden="true"></i>All Reports</a>
    <h1>Financial overview</h1>
    <p class="text-muted">All branches · {{ $start->format('d M Y') }} – {{ $end->format('d M Y') }}</p>
    <form class="report-toolbar" method="get">
        <div><label for="finance-start">From</label><input class="form-control" type="date" id="finance-start" name="start_date" value="{{ $start->toDateString() }}" required></div>
        <div><label for="finance-end">Through</label><input class="form-control" type="date" id="finance-end" name="end_date" value="{{ $end->toDateString() }}" required></div>
        <button class="btn btn-primary" type="submit">Apply</button>
        <a class="btn btn-outline-secondary" href="{{ route('reports.nwc.financial') }}">This month</a>
        <a class="btn btn-outline-secondary" href="{{ route('reports.nwc.financial', ['start_date'=>now()->subMonthNoOverflow()->startOfMonth()->toDateString(), 'end_date'=>now()->startOfMonth()->subDay()->toDateString()]) }}">Last month</a>
    </form>
    @foreach($errors->all() as $error)<div class="alert alert-danger" role="alert">{{ $error }}</div>@endforeach
    @if($report['missingReceipts'])
        <div class="alert alert-warning">
            Completed invoices opened in this period without an active payment receipt · {{ number_format($report['missingReceipts']) }}.
            Their bill amounts are excluded from collections.
            <a class="alert-link" href="{{ route('transxn.index', ['reconciliation'=>'missing_receipt']) }}">Review all dates</a>
        </div>
    @endif
    <div class="report-metrics" aria-label="ZMW summary">
        @foreach($metrics as [$label, $amount, $icon])
            <div class="report-metric">
                <div><span class="report-metric-label">{{ $label }} <span class="report-metric-currency">ZMW</span></span>
                    <strong class="report-metric-value">{{ $money($amount) }}</strong>
                </div>
                <i class="fas fa-{{ $icon }}" aria-hidden="true"></i>
            </div>
        @endforeach
    </div>
    <p class="source-note">Recorded contribution adds operator fees to net ZMW collections and deducts commissions and amounts collected by riders.
        @if($report['riderCollections'] ?? 0) Riders collected ZMW {{ number_format($report['riderCollections']/100,2) }} directly. @endif It excludes other currencies, freight costs, salaries, processing charges and overhead.</p>

    @foreach($report['currencies'] as $currency => $totals)
        <section class="report-section">
            <h2 class="report-section-title">Shipment collections · {{ $currency }}</h2>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Service</th><th class="text-end">Collected</th><th class="text-end">Refunded</th><th class="text-end">Net collections</th></tr></thead>
                    <tbody>
                    @foreach(\App\Services\ShipmentServiceGroup::LABELS as $key => $label)
                        @php $line = $totals['services'][$key]; @endphp
                        @continue($key === 'unclassified' && !$line['gross'] && !$line['refunds'])
                        <tr><td>{{ $label }}</td>
                            @foreach(['gross','refunds','net'] as $field)<td class="text-end">{{ $money($line[$field]) }}</td>@endforeach
                        </tr>
                    @endforeach
                    <tr class="report-total-row"><td>Total · {{ $currency }}</td>
                        @foreach(['gross','refunds','net'] as $field)<td class="text-end">{{ $money($totals[$field]) }}</td>@endforeach
                    </tr>
                    </tbody>
                </table>
            </div>
        </section>
    @endforeach
    <section class="report-section">
        <h2 class="report-section-title">Operator activity · ZMW</h2>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>Role</th><th class="text-end">Float purchased</th><th class="text-end">Daily fees</th><th class="text-end">Delivery fees</th><th class="text-end">Fees restored</th><th class="text-end">Net fees</th><th class="text-end">Commission earned</th><th class="text-end">Reversed</th><th class="text-end">Net commission</th></tr></thead>
                <tbody>
                @foreach($report['operators'] as $role => $row)
                    <tr><td>{{ $role === 'agent' ? 'Agents & partners' : 'Drivers' }}</td>
                        @foreach([$row['purchase'], -$row['daily'], -$row['delivery'], $row['fee_reversal'], $row['netFees'], $row['commission_pending'], -$row['commission_reversal'], $row['netCommission']] as $amount)
                            <td class="text-end">{{ $money($amount) }}</td>
                        @endforeach
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <p class="small text-muted">Float purchases fund operator balances. Only posted fees and commissions affect contribution. Reserved float and payout approvals have no effect.</p>
    </section>
    <details class="report-coverage">
        <summary>How the totals are calculated</summary>
        <div class="report-coverage-content">
            <p>Collections use receipt dates, including split payments. Refunds use their processing dates and invoice currencies. Voided duplicates and pending refund requests are excluded.</p>
            <p>{{ number_format($report['legacy']) }} records use the legacy ZMW currency default. {{ number_format($report['fallback']) }} refunds use invoice totals or accumulated refund amounts at the last recorded refund date.</p>
            <p>The report covers the full selected period. Operator fees and commissions use their posting dates, including any reversals.</p>
        </div>
    </details>
</div>
@endsection
