@php
    $fiscal = $fiscal ?? ((app()->bound(\Modules\Zra\Services\FiscalPresentation::class) || class_exists(\Modules\Zra\Services\FiscalPresentation::class))
        ? app(\Modules\Zra\Services\FiscalPresentation::class)->forInvoice((int) $document->id)
        : null);
@endphp
@if(($fiscal['state'] ?? null) === 'accepted')
<section class="sales-terms fiscal-document">
    <h2>{{ ($fiscal['environment'] ?? null) === 'production' ? 'Accepted fiscal document' : 'Sandbox - not a tax invoice' }}</h2>
    @if(!empty($paymentAcknowledgement))<p>The signature below belongs to the original invoice. This payment acknowledgement is not a separate tax invoice or a new fiscal sale.</p>@endif
    <table style="width:100%;border:0;page-break-inside:avoid"><tr><td style="vertical-align:top;border:0;padding:0;width:68%">
    @foreach(['internal_number'=>'Original invoice', 'sdc_id'=>'SDC ID', 'receipt_number'=>'ZRA invoice / receipt number', 'machine_number'=>'Machine number', 'signature'=>'Fiscal signature', 'internal_data'=>'Internal data', 'published_at'=>'Fiscal publication date/time'] as $field=>$label)
        @if(!empty($fiscal[$field]))<p>{{ $label }}: {{ $fiscal[$field] }}</p>@endif
    @endforeach
    </td><td style="vertical-align:top;border:0;padding:0;text-align:right">
    @if(!empty($fiscal['qr_image']))<img src="{{ $fiscal['qr_image'] }}" width="160" height="160" alt="Scan to verify the original fiscal invoice">@endif
    </td></tr></table>
    @if(!empty($fiscal['qr_url']) && filter_var($fiscal['qr_url'], FILTER_VALIDATE_URL) && in_array(strtolower(parse_url($fiscal['qr_url'], PHP_URL_SCHEME) ?? ''), ['https', 'http'], true))
        <p>Fiscal verification: <a href="{{ $fiscal['qr_url'] }}" rel="noopener noreferrer">{{ $fiscal['qr_url'] }}</a></p>
    @endif
</section>
@endif
