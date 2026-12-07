@extends('cargo::adminLte.layouts.master')
@section('pageTitle', $definition['title'])
@section('content')
@include('reports::style')
<div class="container-fluid operational-report">
    <div class="report-print-header mb-3"><img src="{{ asset('assets/lte/cargo-logo-email.png') }}" alt="New World Cargo" style="width:180px;height:auto;max-height:80px;object-fit:contain"><p class="mt-2">Prepared by {{ auth()->user()->name }} &middot; {{ now()->format('d M Y H:i') }}</p></div>
    <a class="d-inline-block mb-3 report-no-print" href="{{ route('reports.index') }}"><i class="fas fa-arrow-left mr-1" aria-hidden="true"></i>All Reports</a>
    <div class="d-flex flex-wrap justify-content-between align-items-start mb-3">
        <div><h1>{{ $definition['title'] }}</h1><p class="text-muted">{{ \Carbon\Carbon::createFromFormat('!Y-m', $filters['month'])->format('F Y') }} &middot; {{ $filters['branch'] ? $filters['branches']->firstWhere('id', $filters['branch'])->name : 'All permitted branches' }}</p></div>
        <div class="report-no-print mb-2">
            @if ($canExport)
            <a class="btn btn-outline-secondary" href="{{ route('reports.export', ['report' => $report] + request()->only(['month', 'branch_id', 'currency'])) }}"><i class="fas fa-download mr-1" aria-hidden="true"></i>Export CSV</a>
            <button class="btn btn-outline-secondary" type="button" onclick="window.print()"><i class="fas fa-print mr-1" aria-hidden="true"></i>Print summary</button>
            @endif
        </div>
    </div>
    @if(session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    @include('reports::metrics')
    <form class="report-toolbar report-no-print" method="get">
        <input type="hidden" name="register" value="{{ $kind }}">
        <div><label for="report-month">Month</label><input id="report-month" class="form-control" name="month" type="month" value="{{ $filters['month'] }}" required></div>
        <div><label for="report-branch">Branch</label><select id="report-branch" class="form-control" name="branch_id"><option value="">All permitted branches</option>@foreach($filters['branches'] as $branch)<option value="{{ $branch->id }}" {{ $filters['branch'] == $branch->id ? 'selected' : '' }}>{{ $branch->name }}</option>@endforeach</select></div>
        @if ($report === 'storage-fees')<div><label for="report-currency">Currency</label><select id="report-currency" class="form-control" name="currency">@foreach($filters['currencies'] as $code)<option {{ $filters['currency'] === $code ? 'selected' : '' }}>{{ $code }}</option>@endforeach</select></div>@endif
        <button class="btn btn-primary" type="submit"><i class="fas fa-filter mr-1" aria-hidden="true"></i>Apply</button>
    </form>
    <div class="report-print-header source-note">@include('reports::coverage')</div>
    <details class="source-note report-coverage report-no-print">
        <summary><i class="fas fa-info-circle mr-2" aria-hidden="true"></i>Report coverage <span>Recorded registers</span></summary>
        <div class="report-coverage-content">
        @include('reports::coverage')
        </div>
    </details>
    @foreach($sections as $section)
        <section class="report-section">
            <h2 class="report-section-title"><i class="fas fa-table mr-2" aria-hidden="true"></i>{{ $section['title'] }}</h2>
            <div class="table-responsive"><table class="table table-bordered table-hover mb-0">
                <thead><tr>@foreach($section['headers'] as $header)<th scope="col" class="{{ $loop->first ? '' : 'text-right' }}">{{ $header }}</th>@endforeach</tr></thead>
                <tbody>@forelse($section['rows'] as $row)<tr class="{{ $row[0] === 'TOTAL' ? 'report-total-row' : '' }}">@foreach($row as $value)<td class="{{ $loop->first ? '' : 'text-right' }}">{{ $value }}</td>@endforeach</tr>@empty<tr><td colspan="{{ count($section['headers']) }}" class="text-muted py-4 text-center">No entries recorded for this period.</td></tr>@endforelse</tbody>
            </table></div>
        </section>
    @endforeach
    <section class="report-section report-no-print">
        <h2>Registers</h2>
        <nav class="report-tabs" aria-label="Report registers">@foreach($definition['kinds'] as $tab)<a href="{{ route('reports.show', ['report' => $report] + array_merge(request()->only(['month', 'branch_id', 'currency']), ['register' => $tab])) }}" class="{{ $kind === $tab ? 'active' : '' }}" @if($kind === $tab) aria-current="page" @endif>{{ \Modules\Reports\Services\ReportCatalogue::kindLabel($tab) }}</a>@endforeach</nav>
        <div class="d-flex flex-wrap justify-content-between mb-3">
            <form method="get" class="d-flex mb-2">
                @foreach(['month', 'branch_id', 'currency', 'register'] as $param)<input type="hidden" name="{{ $param }}" value="{{ $param === 'register' ? $kind : request($param) }}">@endforeach
                <input class="form-control mr-2" type="search" name="q" value="{{ request('q') }}" aria-label="Search register by reference or destination" placeholder="Reference or destination">
                <button class="btn btn-outline-secondary" aria-label="Search register"><i class="fas fa-search" aria-hidden="true"></i></button>
            </form>
            @if($canManage)<a class="btn btn-primary mb-2" href="{{ route('reports.entries.create', ['report' => $report, 'kind' => $kind]) }}"><i class="fas fa-plus mr-1" aria-hidden="true"></i>Add entry</a>@endif
        </div>
        @if($kind === 'case')<p class="text-muted">Includes earlier cases so unresolved work remains visible.</p>@endif
        <div class="table-responsive"><table class="table table-hover table-bordered">
            <thead><tr><th>Date</th><th>Reference</th><th>Customer / destination</th><th>Officer</th><th>Type / status</th>@if($kind === 'storage')<th class="text-right">Amount</th>@endif<th>Actions</th></tr></thead>
            <tbody>
                @forelse($entries as $entry)
                    <tr>
                        <td class="text-nowrap">{{ $entry->event_date }}</td>
                        <td><a style="color:#012642;text-decoration:underline" href="{{ route('reports.entries.show', ['report' => $report, 'kind' => $kind, 'id' => $entry->id]) }}">{{ $entry->reference }}</a></td>
                        <td>{{ $customers[$entry->client_id] ?? $entry->destination ?? '-' }}</td>
                        <td>{{ $officers[$entry->officer_id] ?? '-' }}</td>
                        <td>{{ $entry->entry_type ?: $entry->status ?: $entry->cargo_mode ?: '-' }}@if($kind === 'case') &middot; {{ $entry->resolved_date ? 'Resolved '.$entry->resolved_date : 'Open' }}@endif</td>
                        @if($kind === 'storage')<td class="text-right text-nowrap">{{ $entry->currency }} {{ number_format($entry->amount, 2) }}</td>@endif
                        <td>@if($canManage)<a class="btn btn-sm btn-outline-secondary" href="{{ route('reports.entries.edit', ['report' => $report, 'kind' => $kind, 'id' => $entry->id]) }}" aria-label="Edit {{ $entry->reference }}" title="Edit entry"><i class="fas fa-pen" aria-hidden="true"></i></a>@else &mdash; @endif</td>
                    </tr>
                @empty
                    <tr><td colspan="{{ $kind === 'storage' ? 7 : 6 }}" class="text-center text-muted py-4">No entries found.</td></tr>
                @endforelse
            </tbody>
        </table></div>
        {{ $entries->links() }}
    </section>
</div>
@endsection
