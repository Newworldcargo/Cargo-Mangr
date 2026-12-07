@php
    // Display the same summary values as the tables; do not calculate another set of totals.
    if ($report === 'customer-care') {
        $metrics = [
            ['Unique clients', $sections[0]['rows'][0][1], 'users'],
            ['Reminders sent', $sections[0]['rows'][4][1], 'bell'],
            ['Cases resolved', $sections[2]['rows'][0][3], 'check-circle'],
            ['Open at month end', $sections[2]['rows'][0][4], 'comments'],
        ];
    } elseif ($report === 'copperbelt-deliveries') {
        $deliveries = collect($sections[0]['rows'])->last() ?: ['TOTAL', 0, 0, 0];
        $trips = collect($sections[1]['rows'])->last() ?: ['TOTAL', 0];
        $metrics = [['Deliveries completed', $deliveries[3], 'box'], ['Air deliveries', $deliveries[1], 'plane'], ['Sea deliveries', $deliveries[2], 'ship'], ['Trips departed', $trips[1], 'truck']];
    } else {
        $totals = collect($sections[0]['rows'])->last() ?: array_fill(0, 9, '0.00');
        $metrics = [['Total billed', $totals[3], 'file-invoice-dollar'], ['Payments received', $totals[6], 'coins'], ['Approved waivers', $totals[7], 'file-signature'], ['Net billed', $totals[8], 'calculator']];
    }
@endphp
<div class="report-metrics report-no-print" aria-label="Report summary">
    @foreach($metrics as [$label, $value, $icon])
        <div class="report-metric">
            <div><span class="report-metric-label">{{ $label }}@if($report === 'storage-fees') <span class="report-metric-currency">{{ $filters['currency'] }}</span>@endif</span><strong class="report-metric-value">{{ is_numeric($value) && $report !== 'storage-fees' ? number_format($value) : $value }}</strong></div>
            <i class="fas fa-{{ $icon }}" aria-hidden="true"></i>
        </div>
    @endforeach
</div>
