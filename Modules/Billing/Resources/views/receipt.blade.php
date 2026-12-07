@php
$customer=json_decode($document->customer_snapshot,true)??[];
$issuer=json_decode($document->issuer_snapshot,true)??[];
$meta=json_decode($document->document_details??'{}',true)??[];
$money=fn($value)=>$document->currency.' '.number_format($value/100,2);
@endphp
<!doctype html><html><head><meta charset="utf-8"><style>
@page{margin:28px}body{font-family:DejaVu Sans,sans-serif;font-size:11px;color:#17232d}h1,h2{color:#012642}h1{font-size:23px;margin:8px 0}h2{font-size:14px;margin:6px 0}p{margin:5px 0;overflow-wrap:break-word}
table{width:100%;border-collapse:collapse;margin:6px 0}th,td{padding:5px 5px;border-bottom:1px solid #dde3e9;text-align:left}th{color:#012642}td.money{text-align:right}tr{page-break-inside:avoid}thead{display:table-header-group}
.total{font-size:15px;font-weight:bold;background:#f1f5f8}.fiscal-document{page-break-inside:avoid;border-top:3px solid #f6c620;padding-top:12px;font-size:10px}footer{margin-top:24px;border-top:4px solid #f6c620;padding-top:12px}.notice{border:1px solid #bcc9d2;padding:10px}
</style></head><body>
<img src="{{ public_path('assets/lte/cargo-logo-email.png') }}" width="125" height="50" alt="New World Cargo">
<h1>PAYMENT RECEIPT</h1><h2>{{ $receipt->receipt_number }}</h2>
<table style="border:0"><tr><td style="border:0;width:50%;vertical-align:top"><strong>{{ $issuer['name']??'New World Cargo' }}</strong><p>{{ $issuer['branch']??'' }}</p><p>{{ $issuer['address']??'' }}</p>
@if(!empty($issuer['tpin']))<p>Supplier TPIN: {{ $issuer['tpin'] }}</p>@endif
</td><td style="border:0;vertical-align:top"><h2>Received from</h2><strong>{{ $customer['name']??'' }}</strong><p>{{ $meta['customer_address']??$customer['address']??'' }}</p>
@if(!empty($meta['customer_tpin']??$customer['tpin']??null))<p>Customer TPIN: {{ $meta['customer_tpin']??$customer['tpin'] }}</p>@endif
</td></tr></table><p>Invoice: {{ $document->number }} | Issued: {{ $document->issued_at??$document->issue_date }}</p>
@if(!empty($meta['order_reference']))<p>Order / PO: {{ $meta['order_reference'] }}</p>@endif
<table><tr><td>Date received</td><td class="money">{{ $receipt->paid_on }}</td></tr><tr><td>Recorded at ({{ config('app.timezone') }})</td><td class="money">{{ $receipt->created_at }}</td></tr>
<tr><td>Payment method</td><td class="money">{{ ucfirst(str_replace('_',' ',$receipt->method)) }}</td></tr><tr><td>Payment reference</td><td class="money">{{ $receipt->reference?:'—' }}</td></tr>
<tr class="total"><td>Amount received — this payment</td><td class="money">{{ $money($receipt->amount_minor) }}</td></tr>
<tr><td>{{ $billingSummary['credited_minor'] > 0 ? 'Unpaid amount after this payment, before credit adjustments' : 'Balance after this payment' }}</td><td class="money">{{ $money($receipt->balance_after_minor) }}</td></tr></table>
@if($billingSummary['credited_minor'] > 0)<p>Current accepted credits: {{ $money($billingSummary['credited_minor']) }}. Current balance due: {{ $money($billingSummary['balance_minor']) }} (as at {{ now()->format('Y-m-d H:i') }} {{ config('app.timezone') }}).</p>
@if($billingSummary['credit_balance_minor'] > 0)<p>Current credit balance (not refunded): {{ $money($billingSummary['credit_balance_minor']) }}</p>@endif @endif
<h2>Original invoice services</h2><p>These values describe the full invoice, not an additional charge for this payment.</p>
<table><thead><tr><th>Service</th><th>Quantity / unit</th><th>Net after discount</th><th>Tax</th><th>Total</th></tr></thead><tbody>
@foreach($items as $item)<tr><td>{{ $item->description }}</td><td>{{ number_format(($item->quantity_thousandths??($item->quantity_hundredths??0)*10)/1000,3) }} {{ $item->unit??'' }}</td><td class="money">{{ $money($item->subtotal_minor-$item->discount_minor) }}</td><td class="money">{{ $money($item->tax_minor) }}</td><td class="money">{{ $money($item->total_minor) }}</td></tr>@endforeach
</tbody></table>
@include('billing::tax-summary')
<p>Original invoice total: <strong>{{ $money($document->total_minor) }}</strong></p>
@if(($fiscal['state']??null)==='accepted')
@include('billing::fiscal-document',['paymentAcknowledgement'=>true])
@else
<p class="notice">Payment acknowledgement only — not a tax invoice. Fiscal confirmation for the original invoice is not available on this receipt.</p>
@endif
<footer>Thank you for your payment.<br>New World Cargo</footer></body></html>
