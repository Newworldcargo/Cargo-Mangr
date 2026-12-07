@extends('cargo::adminLte.layouts.master')
@section('pageTitle', 'ZRA fiscal status')
@section('content')
<div class="container-fluid">
    <h1 class="h3 mb-3">ZRA fiscal status</h1>
    @include('zra::partials.messages')
    <p><a href="{{ route('zra.evidence') }}">VSDC evidence</a></p>
    <p class="alert alert-info">Prepared invoices need fiscal mappings before sandbox submission. Open a document to review its setup. Preparation does not submit a sale, change payment status, or confirm ZRA acceptance.</p>
    <form method="get" action="{{ route('zra.index') }}" class="form-inline mb-3">
        <label for="status" class="mr-2">Show</label>
        <select id="status" name="status" class="form-control mr-2">
            @foreach([''=>'All documents','pending'=>'Pending','attention'=>'Failed / needs attention','accepted'=>'Accepted','retried'=>'Retried'] as $value=>$label)
            <option value="{{ $value }}" @selected(request('status', '') === $value)>{{ $label }}</option>
            @endforeach
        </select>
        <label for="search" class="sr-only">Invoice or shipment receipt reference</label><input id="search" name="search" value="{{ request('search') }}" maxlength="100" placeholder="Invoice or shipment receipt" class="form-control mr-2">
        <label for="branch_id" class="mr-2">Branch</label>
        <select id="branch_id" name="branch_id" class="form-control mr-2">
            <option value="">All accessible branches</option>
            @foreach ($branches as $branch)<option value="{{ $branch->id }}" @selected(request('branch_id') == $branch->id)>{{ $branch->name }}</option>@endforeach
        </select>
        <button class="btn btn-primary" type="submit">Filter</button>
    </form>
    @if ($isShipmentReceiptSearch)
        @if ($receipt)
            <div class="alert alert-info" role="status">
                <strong>Shipment receipt {{ $receipt->receipt_number }}</strong>
                <div>{{ $receipt->code }} · {{ $branches->firstWhere('id', $receipt->collection_branch_id)?->name }} · {{ $receipt->created_at }}</div>
                <div>{{ substr_count($receipt->receipt_number, '-') === 2 ? 'Payment received' : 'Bill total' }} {{ $receipt->currency }} {{ number_format($receipt->amount, 2) }} · {{ ucfirst(str_replace('_', ' ', $receipt->status)) }}</div>
                <div>This shipment receipt has no Sales invoice link for ZRA submission.</div>
            </div>
        @else
            <p class="alert alert-warning" role="status">No shipment receipt matched in the selected collection branches.</p>
        @endif
    @endif
    <div class="card"><div class="card-header"><h2 class="card-title">Fiscal documents</h2></div>
        <div class="card-body table-responsive"><table class="table table-striped">
            <thead><tr><th>Document / invoice</th><th>Branch</th><th>Total</th><th>Status</th><th>Receipt reference</th><th>Recovery</th></tr></thead>
            <tbody>
            @forelse ($documents as $document)
                @php
                    $accepted = $document->state === 'accepted';
                    $state = $document->submission_state ?? $document->state;
                    $pending = in_array($state, ['prepared', 'pending', 'queued', 'sending', 'submitted', 'processing', 'checking'], true);
                @endphp
                <tr>
                    <td><a href="{{ route('zra.documents.show', $document->id) }}">{{ $document->invoice_number }} / #{{ $document->id }}</a><br><small>{{ $document->kind === 'credit_note' ? 'Credit note' : 'Invoice' }}</small></td>
                    <td>{{ $branches->firstWhere('id', $document->branch_id)->name ?? 'Branch #'.$document->branch_id }}</td>
                    <td>{{ $document->currency }} {{ number_format($document->total_minor / 100, 2) }}</td>
                    <td><span class="badge badge-{{ $accepted ? 'success' : ($pending ? 'secondary' : 'warning') }}">{{ $accepted ? 'Accepted' : ($document->state === 'cancelled' ? 'Cancelled' : ($pending ? 'Pending' : 'Needs attention')) }}</span>
                        @if ($state === 'prepared')<small class="d-block">Awaiting fiscal mapping</small>@endif
                        @if ($document->submission_id)<small class="d-block">Attempts: {{ $document->attempts }}</small>@endif
                        @if ($state === 'blocked')<small class="d-block">Not sent. Review setup before retrying.</small>@endif
                        @if ($state === 'uncertain')<small class="d-block">Confirmation missing. Check status before retrying.</small>@endif
                        @if ($state === 'checking')<small class="d-block">Checking the existing invoice reference.</small>@endif
                        @if ($state === 'queued' && $document->last_error)<small class="d-block">Queue delayed. Your request is saved; see submission history.</small>@endif
                    </td>
                    <td>@include('zra::partials.fiscal_metadata', ['fiscalDocument' => $document])</td>
                    <td>
                        @if ($submissionEnabled && $canOperate && ($document->kind !== 'credit_note' || $canApproveCredits) && !$accepted && $document->submission_id)
                            @include('zra::partials.recovery', ['submissionId' => $document->submission_id, 'state' => $state, 'attempts' => $document->attempts])
                        @endif
                    </td>
                </tr>
            @empty<tr><td colspan="6">No fiscal documents in this branch scope.</td></tr>@endforelse
            </tbody>
        </table>{{ $documents->links() }}</div>
    </div>
    @if ($canOperate)
    <div class="card"><div class="card-header"><h2 class="card-title">Prepare an issued invoice</h2></div><div class="card-body">
        <p>Select an issued invoice to preserve its fiscal snapshot. Item classifications and tax mappings must be configured before submission becomes available.</p>
        @if ($invoices->count())
        <form method="post" action="{{ route('zra.prepare') }}">
            @csrf<input type="hidden" name="request_key" value="{{ $requestKey }}">
            <div class="form-group"><label for="invoice_id">Invoice</label><select id="invoice_id" name="invoice_id" required class="form-control">
                @foreach ($invoices as $invoice)<option value="{{ $invoice->id }}">{{ $invoice->number ?: '#'.$invoice->id }} — {{ $invoice->currency }} {{ number_format($invoice->total_minor / 100, 2) }}</option>@endforeach
            </select></div>
            <button type="submit" class="btn btn-primary">Prepare invoice</button>
        </form>
        {{ $invoices->links() }}
        @else<p>No issued invoices awaiting preparation in this branch scope.</p>@endif
    </div></div>
    @endif
</div>
@endsection
