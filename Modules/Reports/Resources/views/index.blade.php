@extends('cargo::adminLte.layouts.master')

@section('pageTitle', 'Reports')

@section('content')
    <div class="container-fluid report-directory">
        <header class="report-directory-header"><div class="report-directory-heading-icon"><i class="fas fa-chart-line" aria-hidden="true"></i></div><h1>Reports</h1></header>
        @foreach (['Sales', 'Customer Care', 'Dispatch'] as $category)
        @php($items = $catalogue->filter(fn ($item) => $item['category'] === $category))
        @if ($items->isNotEmpty() || ($category === 'Sales' && auth()->user()->can('view-nwc-reports')))
        <h2 class="report-category-heading"><i class="fas fa-{{ ['Sales' => 'file-invoice-dollar', 'Customer Care' => 'headset', 'Dispatch' => 'truck'][$category] }}" aria-hidden="true"></i>{{ $category }}</h2>
        <div class="row mb-4">
            @if ($category === 'Sales')
            @can('view-nwc-reports')
                <div class="col-12 col-md-6 col-xl-4 mb-3">
                    <a href="{{ route('reports.nwc.index') }}" class="report-directory-entry d-flex align-items-start h-100">
                        <span class="report-directory-icon mr-3"><i class="fas fa-chart-line" aria-hidden="true"></i></span>
                        <span class="flex-grow-1">
                            <span class="d-block font-weight-bold mb-2">Transactions Report</span>
                            <span class="d-block text-muted">Shipment bills, payments and receipts by date, branch, cashier and cargo type.</span>
                        </span>
                        <i class="fas fa-arrow-right report-directory-arrow ml-3 mt-1" aria-hidden="true"></i>
                    </a>
                </div>
                @if(\Modules\Reports\Http\Controllers\FinancialOverviewController::allowed(auth()->user()))
                <div class="col-12 col-md-6 col-xl-4 mb-3">
                    <a href="{{ route('reports.nwc.financial') }}" class="report-directory-entry d-flex align-items-start h-100">
                        <span class="report-directory-icon mr-3"><i class="fas fa-coins" aria-hidden="true"></i></span>
                        <span class="flex-grow-1">
                            <span class="d-block font-weight-bold mb-2">Financial overview</span>
                            <span class="d-block text-muted">Local and international collections, refunds, operator fees and commissions across all branches.</span>
                        </span>
                        <i class="fas fa-arrow-right report-directory-arrow ml-3 mt-1" aria-hidden="true"></i>
                    </a>
                </div>
                @endif
            @endcan
            @endif
            @foreach ($items as $key => $item)
                <div class="col-12 col-md-6 col-xl-4 mb-3">
                    <a href="{{ route('reports.show', $key) }}" class="report-directory-entry d-flex align-items-start h-100">
                        <span class="report-directory-icon mr-3"><i class="fas fa-{{ $item['icon'] }}" aria-hidden="true"></i></span>
                        <span class="flex-grow-1"><span class="d-block font-weight-bold mb-2">{{ $item['title'] }}</span><span class="d-block text-muted">{{ $item['description'] }}</span></span>
                        <i class="fas fa-arrow-right report-directory-arrow ml-3 mt-1" aria-hidden="true"></i>
                    </a>
                </div>
            @endforeach
        </div>
        @endif
        @endforeach
    </div>
    <style>
        .report-directory-header { display: flex; align-items: center; gap: 14px; padding: 6px 0 26px; }
        .report-directory-header h1 { margin: 0; font-size: 28px; font-weight: 600; color: #012642; }
        .report-directory-heading-icon { background: #f7c600; color: #012642; width: 46px; height: 46px; display: grid; place-items: center; border-radius: 8px; font-size: 21px; }
        .report-category-heading { display: flex; align-items: center; gap: 10px; font-size: 17px; font-weight: 600; color: #012642; padding-bottom: 14px; margin-bottom: 18px; border-bottom: 1px solid #dce4ea; }
        .report-category-heading i { font-size: 15px; color: #698092; }
        .report-directory-entry { padding: 24px 20px; border: 1px solid #e0e6ec; border-top: 3px solid #f7c600; border-radius: 8px; background: #fff; color: #012642; line-height: 1.6; box-shadow: 0 3px 10px #01264208; min-height: 150px; }
        .report-directory-entry .font-weight-bold { font-size: 17px; line-height: 1.4; }
        .report-directory-entry .text-muted { font-size: 14px; }
        .report-directory-entry:hover { color: #012642; border-color: #012642; background: #fff; box-shadow: 0 5px 16px #01264214; text-decoration: none; }
        .report-directory-entry:focus-visible { outline: 3px solid #012642; outline-offset: 3px; }
        .report-directory-icon { width: 40px; height: 40px; display: grid; place-items: center; flex-shrink: 0; background: #edf3f7; color: #012642; border-radius: 6px; font-size: 19px; }
        .report-directory-arrow { color: #647c8e; font-size: 14px; }
        @media (max-width: 600px) { .report-directory-entry { padding: 20px 16px; min-height: 140px; } .report-directory-header h1 { font-size: 26px; } }
    </style>
@endsection
