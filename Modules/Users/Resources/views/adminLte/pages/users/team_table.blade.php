@php
    $table_id = 'team_members';
    $filters = ['branch','status'];
@endphp
<div class="card">
    <div class="card-header border-0 pt-6">
        <div class="card-title">
            @include('adminLte.components.modules.datatable.search')
        </div>
        <div class="card-toolbar">
            <div class="d-flex flex-wrap align-items-center" id="team_members_custom_filter">
                @if($pending->total())
                    <a href="#team-pending" class="btn btn-light-primary m-1">Pending approval ({{ $pending->total() }})</a>
                @endif
                @include('adminLte.components.modules.datatable.datatable_length')
                @include('adminLte.components.modules.datatable.reload')
                <x-table-filter :table_id="$table_id" :filters="$filters">
                    <div class="mb-5">
                        <label class="form-label fw-bold" for="team_branch">Branch</label>
                        <select id="team_branch" class="form-control form-select form-select-solid">
                            <option value="">All branches</option>
                            @foreach($branches as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                        </select>
                    </div>
                    <div class="mb-5">
                        <label class="form-label fw-bold" for="team_status">Status</label>
                        <select id="team_status" class="form-control form-select form-select-solid">
                            <option value="">All statuses</option>
                            @foreach($statuses as $key=>$name)<option value="{{ $key }}">{{ $name }}</option>@endforeach
                        </select>
                    </div>
                </x-table-filter>
                @include('adminLte.components.modules.datatable.export')
                @if($can('create'))
                    @if($app === 'agent')
                        <a class="btn btn-primary m-1" href="{{ $url }}?add=1">Add Partner Agent</a>
                    @else
                        <a class="btn btn-primary m-1" href="{{ route('drivers.create') }}">Add driver</a>
                    @endif
                @endif
            </div>
        </div>
    </div>
    <div class="card-body pt-6">{{ $dataTable->table() }}</div>
</div>
@section('styles')
    <link rel="stylesheet" href="{{ asset('assets/lte/plugins/custom/datatables/datatables.bundle.css') }}">
    <style>
        #team_members .team-contact { min-width: 0; overflow-wrap: anywhere; white-space: normal; }
        @media (max-width: 767px) {
            #team_members .team-contact { max-width: 46vw; }
            #team_members_wrapper .dataTables_scrollBody { min-height: 0; }
        }
    </style>
@endsection
@section('scripts')
    <script src="{{ asset('assets/lte/plugins/custom/datatables/datatables.bundle.js') }}"></script>
    {{ $dataTable->scripts() }}
@endsection
