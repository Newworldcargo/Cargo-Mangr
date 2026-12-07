@extends('cargo::adminLte.layouts.master')
@section('pageTitle', $entry->reference)
@section('content')
@include('reports::style')
<div class="container-fluid operational-report">
    <a class="d-inline-block mb-3" href="{{ route('reports.show', ['report' => $report, 'register' => $kind, 'month' => substr($entry->event_date, 0, 7), 'branch_id' => $entry->branch_id, 'currency' => $entry->currency]) }}"><i class="fas fa-arrow-left mr-1" aria-hidden="true"></i>{{ $definition['title'] }}</a>
    <div class="d-flex align-items-center justify-content-between mb-4"><h1>{{ $entry->reference }}</h1>@if($canManage)<a class="btn btn-primary" href="{{ route('reports.entries.edit', ['report' => $report, 'kind' => $kind, 'id' => $entry->id]) }}"><i class="fas fa-pen mr-1" aria-hidden="true"></i>Edit</a>@endif</div>
    <dl class="report-entry-grid">
        @foreach($fields as $field => $definition)
            @if(isset($values[$field]) && $values[$field] !== '')<div><dt>{{ $definition[0] }}</dt><dd style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $values[$field] }}</dd></div>@endif
        @endforeach
    </dl>
    <h2 class="mt-4">History</h2>
    <div class="table-responsive"><table class="table"><thead><tr><th>Date</th><th>Staff member</th><th>Action</th></tr></thead><tbody>@forelse($history as $event)<tr><td>{{ $event->created_at }}</td><td>{{ $event->user->name ?? 'Former staff member' }}</td><td>{{ $event->event === 'report_entry_created' ? 'Created' : 'Updated' }}</td></tr>@empty<tr><td colspan="3">No history recorded.</td></tr>@endforelse</tbody></table></div>
    {{ $history->links() }}
</div>
@endsection
