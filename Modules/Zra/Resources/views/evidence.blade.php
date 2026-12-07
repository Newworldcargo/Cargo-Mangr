@extends('cargo::adminLte.layouts.master')
@section('pageTitle', 'VSDC evidence')
@section('content')
<div class="container-fluid">
    <h1 class="h3 mb-3">VSDC evidence</h1>
    @include('zra::partials.messages')
    <p><a href="{{ route('zra.index') }}">Fiscal status</a></p>
    <form action="{{ route('zra.evidence') }}" method="get" class="form-inline mb-3">
        <label for="outcome" class="mr-2">Outcome</label>
        <select id="outcome" name="outcome" class="form-control mr-2">
            @foreach (['all'=>'All outcomes', 'successful'=>'Successful', 'attention'=>'Failed or needs attention'] as $value=>$label)
                <option value="{{ $value }}" @selected(request('outcome', 'all') === $value)>{{ $label }}</option>
            @endforeach
        </select>
        <label for="reference" class="sr-only">Invoice or test reference</label>
        <input id="reference" name="reference" value="{{ request('reference') }}" maxlength="100" placeholder="Invoice or test reference" class="form-control mr-2">
        <button type="submit" class="btn btn-primary">Filter</button>
    </form>
    <div class="card"><div class="card-body table-responsive">
        <table class="table table-striped">
            <thead><tr><th>Time ({{ config('app.timezone') }})</th><th>Source</th><th>Reference</th><th>Operation</th><th>Outcome</th><th>VSDC response</th></tr></thead>
            <tbody>
            @forelse ($entries as $entry)
                <tr><td>{{ $entry->started_at }}</td>
                    <td>{{ ['sandbox_test'=>'Isolated sandbox test', 'setup'=>'Device setup', 'invoice'=>'Sales invoice'][$entry->origin] ?? $entry->origin }}</td>
                    <td>@if($entry->document_id)<a href="{{ route('zra.documents.show', $entry->document_id) }}">{{ $entry->reference }}</a>@else{{ $entry->reference ?? '—' }}@endif</td>
                    <td>{{ ['send'=>'POST /trnsSales/saveSales', 'lookup'=>'POST /trnsSales/selectInvoice'][$entry->endpoint] ?? $entry->endpoint }}</td>
                    <td>{{ ucfirst(str_replace('_', ' ', $entry->outcome)) }}</td>
                    <td>{{ $entry->http_status ? 'HTTP '.$entry->http_status : 'No HTTP response' }}@if($entry->result_code) · Result {{ $entry->result_code }}@endif
                        @if($entry->message)<div class="small">{{ $entry->message }}</div>@endif</td></tr>
            @empty
                <tr><td colspan="6">No matching evidence.</td></tr>
            @endforelse
            </tbody>
        </table>
        {{ $entries->links() }}
    </div></div>
</div>
@endsection
