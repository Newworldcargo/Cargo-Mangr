@php
    $table_id = 'team_members';
    $filters = ['branch','status'];
@endphp
<div class="card" id="team-roster">
    @if($app === 'agent')
        <div class="team-heading"><h3 class="m-0">Agents &amp; Partners</h3></div>
    @else
        <div class="team-heading d-flex align-items-center justify-content-between flex-wrap">
            <h3 class="m-0">Driver approvals</h3>
            <a href="{{ route('drivers.index') }}" class="btn btn-sm btn-light">All drivers</a>
        </div>
    @endif
    <div class="card-header border-0">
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
                        <a class="btn btn-primary m-1" href="{{ $url }}?add=1">Add driver</a>
                    @endif
                @endif
            </div>
        </div>
    </div>
    <div class="card-body pt-0">{{ $dataTable->table() }}</div>
</div>
@section('styles')
    <link rel="stylesheet" href="{{ asset('assets/lte/plugins/custom/datatables/datatables.bundle.css') }}">
    <style>
        #team-roster .team-heading { padding: 1.25rem 2rem 0; gap: .5rem; }
        #team-roster .card-header { min-height: 0; padding: 1rem 2rem; }
        #team-roster .card-body { padding-inline: 2rem; }
        #team-roster .card-title, #team-roster .card-toolbar { margin: 0; }
        #team_members_wrapper > .dt-buttons { display: none; }
        #team_members_wrapper .dataTables_scrollHead th { padding-block: .8rem !important; }
        #team_members_wrapper .dataTables_scrollBody { min-height: 0; }
        #team_members tbody td { padding-block: .75rem !important; font-size: .94rem; }
        #team_members .team-contact { min-width: 0; overflow-wrap: anywhere; white-space: normal; }
        #team_members .team-contact a { color: #173856 !important; font-weight: 600; }
        #team_members .team-contact a:hover { text-decoration: underline; }
        #team_members .team-contact span { font-size: .875rem; }
        #team_members .badge { font-size: .8rem; }
        #team-pending { margin-top: 1rem; scroll-margin-top: 6rem; overflow-wrap: anywhere; }
        @media (max-width: 767px) {
            #team-roster .team-heading h3 { font-size: 1.2rem; font-weight: 600; }
            #team-roster .team-heading, #team-roster .card-header, #team-roster .card-body { padding-inline: 1rem; }
            #team-roster .card-title, #team-roster .card-title > div, #team-roster .card-toolbar,
            #team_members_custom_filter, #team_members_input_search { width: 100% !important; }
            #team_members_custom_filter { gap: .35rem; margin-top: .5rem; justify-content: space-between; }
            #team_members_custom_filter .btn.m-1 { margin: 0 !important; padding-inline: .4rem; font-size: .85rem; min-height: 38px; }
            #team_members_custom_filter .buttons-export-table svg,
            #team_members_custom_filter > button[data-kt-menu-trigger] svg { display: none; }
            #team_members_custom_filter > a { flex: 1 0 100%; }
            #team_members .team-contact { max-width: 44vw; }
            #team_members_wrapper .dataTables_scrollHead th { font-size: .8rem; }
            #team_members .team-contact span { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
            #team_members tbody td { vertical-align: middle; }
        }
    </style>
@endsection
@section('scripts')
    <script src="{{ asset('assets/lte/plugins/custom/datatables/datatables.bundle.js') }}"></script>
    {{ $dataTable->scripts() }}
@endsection
