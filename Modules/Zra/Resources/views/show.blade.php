@extends('cargo::adminLte.layouts.master')
@section('pageTitle', 'Fiscal document #'.$document->id)
@section('content')
<div class="container-fluid">
    <h1 class="h3">Fiscal document #{{ $document->id }}</h1>
    <p class="zra-no-print"><a href="{{ route('zra.index') }}">Back to fiscal status</a> <button type="button" class="btn btn-sm btn-outline-secondary ml-2" onclick="window.print()">Print</button></p>
    <div class="zra-no-print">@include('zra::partials.messages')</div>
    <p class="alert alert-info zra-no-print">Sandbox only. Submission requires an enabled sandbox connection and explicit service mappings. Sandbox acceptance and credit drafts do not change billing balances.</p>
    @if ($document->environment === 'sandbox')<p class="font-weight-bold border p-2">Sandbox — not a tax invoice</p>@endif
    @unless ($snapshotAvailable)<p class="alert alert-warning" role="alert">Saved document details could not be verified. Contact your administrator. Submission history is available below.</p>@endunless
    <div class="card"><div class="card-body">
        <p>{{ $document->kind === 'credit_note' ? 'Credit note' : 'Invoice' }} #{{ $document->invoice_id }} — {{ $document->currency }} {{ number_format($document->total_minor / 100, 2) }}</p>
        <p>Prepared {{ $document->created_at }} ({{ config('app.timezone') }})</p>
        <p>Status: <strong>{{ ['accepted' => 'Accepted', 'prepared' => 'Pending — awaiting fiscal mapping', 'queued' => 'Pending', 'sending' => 'Sending', 'checking' => 'Checking status', 'cancelled' => 'Cancelled'][$document->state] ?? 'Needs attention' }}</strong></p>
        @include('zra::partials.fiscal_metadata', ['fiscalDocument' => $document])
        <table class="table"><thead><tr><th>Line</th><th>Total</th><th>Tax</th></tr></thead><tbody>
        @foreach ($lines as $line)<tr><td>{{ $line['description'] }}</td><td>{{ number_format($line['total_minor'] / 100, 2) }}</td><td>{{ number_format($line['tax_minor'] / 100, 2) }}</td></tr>@endforeach
        </tbody></table>
    </div></div>
    <div class="zra-no-print">
    <div class="card"><div class="card-header"><h2 class="card-title">Submission history</h2></div>
        <div class="card-body table-responsive">
            <p>Times shown in {{ config('app.timezone') }}. An unanswered request is not proof of failure. Retry only when the recovery controls allow it.</p>
            @if ($submissionEnabled && $canApprove && $submission)
                @include('zra::partials.recovery', ['submissionId' => $submission->id, 'state' => $submission->state, 'attempts' => $submission->attempts])
            @endif
            <table class="table table-striped"><thead><tr><th>Started / completed</th><th>Action / attempt</th><th>Outcome</th><th>Response</th><th>Requested by</th><th>Details</th></tr></thead><tbody>
            @forelse($evidence as $entry)
            <tr><td>{{ $entry->started_at }}<br>{{ $entry->finished_at ?? 'Awaiting completion' }}</td>
                <td>{{ ucfirst($entry->operation) }} / {{ $entry->attempt }}</td><td>{{ ucfirst(str_replace('_',' ', $entry->outcome)) }}</td>
                <td>{{ $entry->http_status ? 'HTTP '.$entry->http_status : 'No HTTP response' }}<br>{{ $entry->result_code ? 'Result '.$entry->result_code : '' }}</td>
                <td>{{ $entry->actor_name ?? 'Background worker' }}</td><td>{{ $entry->message }}
                    @if($entry->endpoint_path || $entry->request_hash)
                        <details class="mt-1">
                            <summary>{{ $entry->endpoint_path ? 'Endpoint details' : 'Request fingerprint' }}</summary>
                            @if($entry->endpoint_path)
                                <div class="mt-1"><strong>VSDC route</strong> <code>POST {{ $entry->endpoint_path }}</code></div>
                            @endif
                            @if($entry->request_hash)
                                <div class="mt-1"><strong>Request fingerprint</strong> <code style="overflow-wrap:anywhere">{{ $entry->request_hash }}</code></div>
                            @endif
                        </details>
                    @endif
                </td></tr>
            @empty<tr><td colspan="6">No submission attempts yet.</td></tr>@endforelse
            </tbody></table>{{ $evidence->links() }}
        </div>
    </div>
    @if ($snapshotAvailable && $canApprove && $document->state === 'prepared')
        @if (!$device || !$choices || ($document->kind === 'credit_note' && !$choices['refund']))
        <p class="alert alert-warning">Awaiting mapping references. A system administrator must initialize the sandbox device and synchronize complete codes and classifications for this branch.</p>
        @elseif (!$submissionEnabled)
        <p class="alert alert-warning">Sandbox submission is not available yet. Contact your administrator.</p>
        @else
        <div class="card"><div class="card-header"><h2 class="card-title">Map services and queue sandbox submission</h2></div><div class="card-body">
            <p>Choose the exact registered service mapping for every line. VAT must match the frozen invoice rate and classification. C2 requires an LPO number. This form does not register services with ZRA.</p>
            <form method="post" action="{{ route('zra.documents.enqueue', $document->id) }}">
                @csrf<input type="hidden" name="device_id" value="{{ $device->id }}">
                <div class="form-group"><label for="payment">Payment method</label><select id="payment" name="pmtTyCd" required class="form-control"><option value="">Select payment method</option>@foreach ($choices['payment'] as $code => $label)<option value="{{ $code }}">{{ $code }} — {{ $label }}</option>@endforeach</select></div>
                <div class="form-group"><label for="lpo">LPO number (required for C2)</label><input id="lpo" name="lpoNumber" maxlength="50" class="form-control"></div>
                @if ($document->kind === 'credit_note')
                <div class="form-group"><label for="refund">Credit note reason</label><select id="refund" name="rfdRsnCd" required class="form-control"><option value="">Select credit reason</option>@foreach ($choices['refund'] as $code => $label)<option value="{{ $code }}">{{ $code }} — {{ $label }}</option>@endforeach</select></div>
                @endif
                @foreach ($lines as $line)
                <fieldset class="border rounded p-3 mb-3"><legend class="h6 w-auto px-2">{{ $line['description'] }}</legend>
                    <div class="form-group"><label for="item-{{ $line['id'] }}">Registered service code</label><input id="item-{{ $line['id'] }}" name="items[{{ $line['id'] }}][itemCd]" required maxlength="100" class="form-control"></div>
                    @foreach (['classification' => ['itemClsCd', 'Item classification'], 'package' => ['pkgUnitCd', 'Packaging unit'], 'quantity' => ['qtyUnitCd', 'Quantity unit'], 'vat' => ['vatCatCd', 'VAT category']] as $group => [$field, $label])
                    <div class="form-group"><label for="{{ $field }}-{{ $line['id'] }}">{{ $label }}</label><select id="{{ $field }}-{{ $line['id'] }}" name="items[{{ $line['id'] }}][{{ $field }}]" required class="form-control"><option value="">Select {{ strtolower($label) }}</option>@foreach ($choices[$group] as $code => $name)<option value="{{ $code }}">{{ $code }} — {{ $name }}</option>@endforeach</select></div>
                    @endforeach
                    @if ($document->kind === 'credit_note')<div class="form-group"><label for="credit-qty-{{ $line['id'] }}">Credit quantity (must reconcile with original amount and tax)</label><input id="credit-qty-{{ $line['id'] }}" name="items[{{ $line['id'] }}][creditQty]" type="number" min="0.01" step="0.01" required class="form-control"></div>@endif
                    <div class="form-check"><input type="checkbox" class="form-check-input" id="registered-{{ $line['id'] }}" name="items[{{ $line['id'] }}][registeredService]" value="1" required><label class="form-check-label" for="registered-{{ $line['id'] }}">Service already registered with ZRA</label></div>
                    <small class="text-muted">I confirm this exact mapping is registered as a service without other levies.</small>
                </fieldset>
                @endforeach
                <button type="submit" class="btn btn-primary">Queue sandbox submission</button>
            </form>
        </div></div>
        @endif
    @elseif ($canOperate && !$canApprove && $document->kind === 'credit_note' && $document->state === 'prepared')
        <p class="alert alert-info">Credit draft submission requires credit-note approval permission.</p>
    @endif
    @if ($snapshotAvailable && $canOperate && $document->kind === 'invoice' && $document->state === 'accepted')
    <div class="card"><div class="card-header"><h2 class="card-title">Prepare credit draft</h2></div><div class="card-body">
        <p>Enter the credit amount in {{ $document->currency }}. Leave uncredited lines blank. Previous credit drafts reduce the amount available.</p>
        <form method="post" action="{{ route('zra.documents.credit', $document->id) }}">
            @csrf<input type="hidden" name="request_key" value="{{ $requestKey }}">
            @foreach ($lines as $line)<div class="form-group"><label for="amount-{{ $line['id'] }}">{{ $line['description'] }} — credit amount ({{ $document->currency }})</label><input id="amount-{{ $line['id'] }}" type="number" name="line_amounts[{{ $line['id'] }}]" min="0" max="{{ number_format($line['total_minor'] / 100, 2, '.', '') }}" step="0.01" class="form-control"></div>@endforeach
            <div class="form-group"><label for="reason">Reason</label><textarea id="reason" name="reason" required minlength="5" maxlength="1000" class="form-control"></textarea></div>
            <button type="submit" class="btn btn-primary">Prepare credit draft</button>
        </form>
    </div></div>
    @endif
    @if ($canOperate && $document->kind === 'credit_note' && $document->state === 'prepared')
    <form method="post" action="{{ route('zra.documents.cancel-credit', $document->id) }}" class="mb-3">@csrf<button type="submit" class="btn btn-outline-danger">Cancel credit draft</button></form>
    @endif
    </div>
</div>
<style>
@media print {
    .main-sidebar, .main-header, .main-footer, .control-sidebar, .navbar, .content-header,
    .zra-no-print, nav, footer, form, button { display: none !important; }
    .content-wrapper, .content, .container-fluid { margin: 0 !important; padding: 0 !important; width: 100% !important; }
    .card { box-shadow: none !important; border: 0 !important; }
    body { background: white !important; }
}
</style>
@endsection
