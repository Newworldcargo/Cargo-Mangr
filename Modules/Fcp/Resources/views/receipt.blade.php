@php
    $amount = fn ($field) => $amounts[$field] === null ? 'USD rate unavailable' : 'USD ' . number_format($amounts[$field], 2);
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $number }} | Supplier payment receipt</title>
    <style>
        @page { size: A4; margin: 16mm; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f3f6fa; color: #012642; font: 14px/1.45 system-ui, sans-serif; }
        h1, h2, p { margin: 0; }
        h1 { font-size: 29px; line-height: 1.14; letter-spacing: -.4px; }
        h2 { font-size: 16px; margin: 21px 0 5px; }
        .shell { width: 100%; max-width: 690px; padding: 22px; margin: 16px auto; }
        .toolbar { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; margin-bottom: 16px; }
        .actions { display: flex; flex-wrap: wrap; gap: 8px; }
        .toolbar a, .toolbar button { color: #012642; font: inherit; font-weight: 650; text-decoration: none; }
        .toolbar a:hover { text-decoration: underline; }
        .toolbar button, .toolbar .download { display: inline-flex; align-items: center; min-height: 44px; padding: 8px 14px; border: 1px solid #c7d6e2; border-radius: 10px; background: #fff; cursor: pointer; }
        .toolbar button { color: #fff; background: #012642; border-color: #012642; }
        .toolbar button:hover { background: #17435d; }
        :focus-visible { outline: 2px solid #012642; outline-offset: 3px; }
        .document { background: #fff; border: 1px solid #dbe5ee; border-top: 4px solid #f4c420; border-radius: 15px; padding: 27px; }
        .brand { display: block; width: 125px; height: auto; margin-bottom: 15px; }
        .document-meta, .fine-print { color: #536678; overflow-wrap: anywhere; margin-top: 6px; }
        .confirmation { margin-top: 19px; padding: 14px 17px; border: 1px solid #cde4db; background: #edf8f3; border-radius: 10px; }
        .confirmation-label { display: block; color: #175942; font-weight: 650; }
        .received { display: block; margin-top: 2px; font-size: 26px; line-height: 1.2; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        tr { page-break-inside: avoid; }
        th, td { text-align: left; vertical-align: top; border-bottom: 1px solid #e3ebf2; padding: 7px 0; overflow-wrap: break-word; }
        th { width: 48%; padding-right: 12px; color: #536678; font-weight: 500; }
        td { font-weight: 650; }
        .breakdown td { text-align: right; font-variant-numeric: tabular-nums; }
        .breakdown tr:last-child th, .breakdown tr:last-child td { background: #eff4f8; color: #012642; font-weight: 700; padding: 11px 8px; border: 0; }
        .breakdown tr:last-child td { font-size: 16px; }
        footer { margin-top: 17px; font-size: 12px; }
        @media screen and (max-width: 480px) {
            .shell { padding: 12px; margin-top: 7px; }
            .document { padding: 16px; }
            .toolbar { gap: 10px; }
            .toolbar > a { width: 100%; }
            h1 { font-size: 24px; }
        }
        @media print {
            body { background: #fff; font: 11pt/1.35 'DejaVu Sans', sans-serif; }
            .shell { max-width: none; padding: 0; margin: 0; }
            .toolbar { display: none; }
            .document { border-radius: 0; padding: 18px 20px; }
            .confirmation { background: #f4faf7; }
        }
    </style>
</head>
<body>
    <main class="shell">
        @unless ($download)
            <nav class="toolbar" aria-label="Receipt actions">
                <a href="{{ route('fcp.show', $record->id) }}">← Transaction {{ \Modules\Fcp\Services\FcpLedger::transactionReference($record) }}</a>
                <div class="actions">
                    <a class="download" href="{{ route('fcp.receipt.image', [$record->id, $record->version]) }}">Download receipt image</a>
                    <a class="download" href="{{ route('fcp.receipt', ['id' => $record->id, 'version' => $record->version, 'download' => 1]) }}">Download PDF</a>
                    <button type="button" id="print-receipt">Print receipt</button>
                </div>
            </nav>
        @endunless

        <article class="document" aria-labelledby="receipt-heading">
            <header>
                <img class="brand" src="{{ $logo }}" alt="{{ $logoName }}">
                <h1 id="receipt-heading">Supplier payment receipt</h1>
                <p class="document-meta">FCP NO {{ \Modules\Fcp\Services\FcpLedger::transactionReference($record) }} @if ($branch) · {{ $branch }} @endif</p>
            </header>

            <div class="confirmation">
                <span class="confirmation-label">Supplier received in full</span>
                <strong class="received">{{ $amount('supplier_amount') }}</strong>
            </div>

            <h2>Transfer details</h2>
            <table aria-label="Transfer details">
                <tbody>
                    <tr><th scope="row">Client</th><td>{{ $record->client_name }}</td></tr>
                    <tr><th scope="row">Supplier</th><td>{{ $record->supplier_name }}</td></tr>
                    <tr><th scope="row">Payment route</th><td>{{ $record->route }}</td></tr>
                    <tr><th scope="row">Supplier received on</th><td>{{ \Illuminate\Support\Carbon::parse($record->received_at)->format('d M Y, H:i') }} ({{ config('app.timezone') }})</td></tr>
                    <tr><th scope="row">Confirmation reference</th><td>{{ $record->payment_reference ?: '—' }}</td></tr>
                    @if ($record->invoice_reference)
                        <tr><th scope="row">Supplier invoice reference</th><td>{{ $record->invoice_reference }}</td></tr>
                    @endif
                </tbody>
            </table>

            <h2>Payment breakdown</h2>
            <table class="breakdown" aria-label="Payment breakdown">
                <tbody>
                    <tr><th scope="row">Transfer amount</th><td>{{ $amount('amount') }}</td></tr>
                    <tr><th scope="row">Handling fee ({{ $record->fee_bps / 100 }}%)</th><td>{{ $amount('handling_fee') }}</td></tr>
                    <tr><th scope="row">Total funds</th><td>{{ $amount('total_funds') }}</td></tr>
                </tbody>
            </table>
            <footer class="fine-print">Supplier payment confirmation for transaction {{ \Modules\Fcp\Services\FcpLedger::transactionReference($record) }}. For tax documentation, refer to your invoice.</footer>
        </article>
    </main>
    @unless ($download)
        <script>
            document.getElementById('print-receipt').addEventListener('click', () => window.print());
        </script>
    @endunless
</body>
</html>
