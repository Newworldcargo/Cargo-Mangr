@php
    $reportViewer = auth()->user();
    $showReports = $reportViewer && ($reportViewer->can('view-nwc-reports') || collect(array_keys(\Modules\Reports\Services\ReportCatalogue::all()))->contains(fn ($key) => app(\Modules\Reports\Services\OperationalReports::class)->allowed($reportViewer, $key)));
@endphp
@if($showReports)
<li class="nav-item">
    <a href="{{ route('reports.index') }}" class="nav-link {{ request()->routeIs('reports.*') ? 'active' : '' }}">
        <i class="nav-icon fas fa-chart-line" aria-hidden="true"></i><p>Reports</p>
    </a>
</li>
@endif
