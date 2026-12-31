@extends('cargo::adminLte.layouts.master')
@section('pageTitle', 'Consignments')
@section('content')
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="https://unpkg.com/dropzone@5/dist/min/dropzone.min.css">
<div class="">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div class="flex items-center space-x-3">
            <div class="flex-shrink-0">
                <svg class="w-8 h-8 text-yellow-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"></path>
                </svg>
            </div>
            <div>
                <h2 class="text-2xl font-bold text-yellow-400 tracking-tight">Consignments</h2>
                <p class="text-sm text-gray-600 mt-1">Manage and track your shipment consignments</p>
            </div>
        </div>
        <div>
            @can('import-consignments')
            <button type="button" class="btn btn-info mr-2" data-toggle="modal" data-target="#importModal">
                <i class="fas fa-file-excel"></i> Import Consignments
            </button>
            @endcan
            @can('create-consignments')
            <a href="{{ route('consignment.create') }}" class="btn btn-warning">
                <i class="fas fa-plus"></i> Add New Consignment
            </a>
            @endcan
        </div>
    </div>
    @include('cargo::adminLte.pages.consignments.editor.import-errors')

    <nav class="consignment-cargo-tabs mb-3" aria-label="Consignment cargo type">
        @foreach(['all' => ['All', 'fa-layer-group'], 'air' => ['Air Cargo', 'fa-plane'], 'sea' => ['Sea Cargo', 'fa-ship']] as $type => $tab)
            <a href="{{ route('consignment.index', ['cargo_type' => $type]) }}"
               class="consignment-cargo-tab {{ $cargoType === $type ? 'is-active' : '' }}"
               @if($cargoType === $type) aria-current="page" @endif>
                <span><i class="fas {{ $tab[1] }} mr-1" aria-hidden="true"></i>{{ $tab[0] }}</span>
                <span class="consignment-cargo-count">{{ number_format($consignmentCounts[$type]) }}</span>
            </a>
        @endforeach
    </nav>
    <p class="small text-muted">Storage fees · Air cargo K20/day after 14 days · Sea cargo K100/day after 30 days</p>
    @if (!empty($consignments))
        @include('cargo::adminLte.pages.consignments.editor.table')
    @endif
    @if($consignments->hasPages())
        <div class="mt-3">{{ $consignments->links('pagination::bootstrap-4') }}</div>
    @endif
</div>
<style>
    .consignment-cargo-tabs { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); border-bottom: 1px solid #d5dbe3; }
    .consignment-cargo-tab { display: flex; align-items: center; justify-content: center; flex-wrap: wrap; gap: 8px; min-height: 56px; padding: 12px 8px; color: #475569; border-bottom: 3px solid transparent; font-size: 14px; font-weight: 600; text-align: center; text-decoration: none; }
    .consignment-cargo-tab:hover { color: var(--primary, #007bff); background: #f3f6fa; text-decoration: none; }
    .consignment-cargo-tab.is-active { color: var(--primary, #007bff); border-bottom-color: var(--primary, #007bff); background: #f3f6fa; }
    .consignment-cargo-tab:focus-visible { outline: 2px solid var(--primary, #007bff); outline-offset: -2px; }
    .consignment-cargo-count { padding: 2px 6px; border-radius: 4px; background: #e7ebf0; color: #334155; font-size: 12px; }
</style>

<!-- Update Tracker Modal -->
<div class="modal fade" id="updateTrackerModal" tabindex="-1" role="dialog" aria-labelledby="updateTrackerModalLabel"
    aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg" role="document">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-warning border-0">
                <h5 class="modal-title font-weight-bold text-white" id="updateTrackerModalLabel">
                    <i class="fas fa-shipping-fast mr-2"></i>Update Consignment Tracker
                </h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body p-0">
                <div class="row no-gutters">
                    <div class="col-md-4 bg-white d-flex flex-column align-items-center justify-content-center p-4">
                        <div class="tracking-status text-center">
                            <div class="shipment-illustration mb-4">
                                <img src="{{ asset('assets/anime/earth.gif') }}" alt="">
                            </div>
                            <span class="badge badge-pill badge-primary px-3 py-2">Tracking Active</span>
                            <p class="text-muted small mt-3 mb-0">Last updated: <span id="statusUpdateTime"></span></p>
                        </div>
                        <!-- Current Stage Details with Loader -->
                        <div class="current-stage-details mt-4 text-center">
                            <h6 class="font-weight-bold text-dark mb-1">Current Stage</h6>
                            <div class="mb-2">
                                <div id="currentStageLoader" class="spinner-border spinner-border-sm text-primary d-none" role="status">
                                    <span class="sr-only">Loading...</span>
                                </div>
                                <span id="currentStageName" class="text-primary font-weight-bold"></span>
                            </div>
                            <div>
                                <span id="currentStageDescription" class="text-muted small"></span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-8 py-4 px-4">
                        <form id="updateTrackerForm" action="" method="POST">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="consignment_id" id="consignmentId">
                            <div class="card border-0 shadow-sm mb-4" id="consignmentDetails">
                                <div class="card-header bg-light py-3">
                                    <h6 class="font-weight-bold mb-0 text-dark">
                                        <i class="fas fa-info-circle mr-2 text-primary"></i>Consignment Details
                                    </h6>
                                </div>
                                <div class="card-body">
                                    <div class="row">
                                        <div class="col-md-6">
                                            {{-- <div class="detail-item mb-3">
                                                <span class="text-muted small text-uppercase">Consignment Name</span>
                                                <p class="font-weight-bold mb-1" id="conName"></p>
                                            </div> --}}
                                            <div class="detail-item mb-3">
                                                <span class="text-muted small text-uppercase">Tracking No</span>
                                                <p class="font-weight-bold mb-1" id="modalTracking"></p>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            {{-- <div class="detail-item mb-3">
                                                <span class="text-muted small text-uppercase">Source</span>
                                                <p class="font-weight-bold mb-1" id="sourceDestination"></p>
                                            </div>
                                            <div class="detail-item mb-3">
                                                <span class="text-muted small text-uppercase">Destination</span>
                                                <p class="font-weight-bold mb-1" id="finalDestination"></p>
                                            </div> --}}
                                            <div class="detail-item">
                                                <span class="text-muted small text-uppercase">Last Update</span>
                                                <p class="font-weight-bold mb-1" id="conLastUpdate"></p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="form-group">
                                <label for="trackerStatus" class="font-weight-bold">
                                    <i class="fas fa-map-marker-alt mr-2 text-primary"></i>Update Shipment Status
                                </label>
                                <div class="position-relative">
                                    <div id="statusSelectLoader" class="spinner-border spinner-border-sm text-primary position-absolute d-none" style="right: 10px; top: 10px;">
                                        <span class="sr-only">Loading...</span>
                                    </div>
                                    <select class="form-control custom-select border-0 shadow-sm" name="status" id="trackerStatus" required>
                                        <option value="">Loading status options...</option>
                                    </select>
                                </div>
                            </div>

                            <div class="form-group">
                                <label for="trackerCompletedAt" class="font-weight-bold">Update date and time ({{ config('app.timezone') }})</label>
                                <input type="datetime-local" class="form-control" id="trackerCompletedAt" name="completed_at" required>
                            </div>

                            <div class="modal-footer border-0 px-0 pt-4">
                                <button type="button" class="btn btn-light border shadow-sm px-4" data-dismiss="modal">
                                    <i class="fas fa-times mr-2"></i>Cancel
                                </button>
                                <button type="submit" class="btn btn-primary shadow px-4 btnclicky" id="updateTrackerBtn">
                                    <i class="fas fa-sync-alt mr-2"></i>Update Tracker
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<style>
    /* Modal Enhancement Styles */
    #updateTrackerModal .modal-content {
        border-radius: 8px;
        overflow: hidden;
    }

    #updateTrackerModal .modal-header {
        padding: 1.2rem 1.5rem;
    }

    #updateTrackerModal .bg-gradient-primary {
        background: linear-gradient(135deg, #012642 0%, #2b5db0 100%);
    }

    #updateTrackerModal .custom-select {
        height: 50px;
        background-color: #f8f9fa;
    }

    #updateTrackerModal .custom-select:focus {
        box-shadow: 0 0 0 0.2rem rgba(58, 123, 213, 0.25);
        border-color: #012642;
    }

    #updateTrackerModal .btn-primary {
        background: linear-gradient(135deg, #012642 0%, #012642 100%);
        border: none;
        transition: all 0.3s ease;
    }

    #updateTrackerModal .btn-primary:hover {
        transform: translateY(-2px);
        box-shadow: 0 5px 15px rgba(43, 93, 176, 0.3);
    }

    #updateTrackerModal .tracking-status .badge-primary {
        background-color: #012642;
        font-weight: normal;
    }

    #updateTrackerModal .card-header {
        border-bottom: 1px solid rgba(0,0,0,0.05);
    }

    /* Loader styles */
    #updateTrackerModal .spinner-border {
        width: 1.5rem;
        height: 1.5rem;
    }

    /* Update the status timestamp */
    #updateTrackerModal #statusUpdateTime:empty:before {
        content: "Just now";
        opacity: 0.8;
    }
</style>


@include('cargo::adminLte.pages.consignments.editor.import-modal')
@include('cargo::adminLte.pages.consignments.editor.index')

@include('cargo::adminLte.pages.consignments.editor.warehouse-status-feed')
@endsection

<!-- Scripts -->
@section('scripts')
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://unpkg.com/dropzone@5/dist/min/dropzone.min.js"></script>

<script>
    $(document).ready(function () {
        // Initialize DataTable with state saving
        const dataTable = $('.table').DataTable({
            "paging": true,
            "searching": false,
            "ordering": true,
            "info": true,
            "lengthMenu": [10, 25, 50, 100],
            "columnDefs": [
                { "orderable": false, "targets": 8 }
            ],
            "stateSave": true, // Enable state saving
            "stateDuration": -1 // Save state indefinitely
        });

        // Handle update tracker button click - works for dynamically loaded rows
        $(document).on('click', '.update-tracker-btn', function() {
            const consignmentId = $(this).data('id');
            const cargoType = $(this).data('cargo_type') || 'air';
            const parts = new Intl.DateTimeFormat('en-GB', {
                timeZone: @json(config('app.timezone')), year: 'numeric', month: '2-digit', day: '2-digit',
                hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
            }).formatToParts(new Date());
            const dateParts = Object.fromEntries(parts.map(part => [part.type, part.value]));
            const currentTime = `${dateParts.year}-${dateParts.month}-${dateParts.day}T${dateParts.hour}:${dateParts.minute}`;
            $('#trackerCompletedAt').val(currentTime);
            $('#statusUpdateTime, #conLastUpdate').text('Loading...');
            
            // Show loaders
            $('#currentStageLoader').removeClass('d-none');
            $('#statusSelectLoader').removeClass('d-none');
            $('#currentStageName').text('');
            $('#currentStageDescription').text('');
            $('#trackerStatus').html('<option value="">Loading...</option>');
            $('#updateTrackerBtn').prop('disabled', true);

            // Update form action
            $('#updateTrackerForm').attr('action', `/consignment/tracker/update/${consignmentId}`);
            
            // Fetch tracking stages from the database based on cargo type
            $.ajax({
                url: '/api/tracking-stages',
                method: 'GET',
                data: { cargo_type: cargoType },
                success: function(stages) {
                    if ($('#updateTrackerForm').attr('action') !== `/consignment/tracker/update/${consignmentId}`) return;
                    // Populate the select dropdown
                    const $select = $('#trackerStatus');
                    $select.empty();
                    
                    if (stages.length > 0) {
                        stages.forEach((stage) => {
                            const option = new Option(stage.description, stage.id);
                            $select.append(option);
                        });
                    } else {
                        $select.append(new Option('No stages available', ''));
                    }

                    // Hide select loader
                    $('#statusSelectLoader').addClass('d-none');
                    
                    // Fetch and display current stage details
                    $.ajax({
                        url: '/api/get-current-stage',
                        method: 'GET',
                        data: { consignment_id: consignmentId },
                        success: function(data) {
                            if ($('#updateTrackerForm').attr('action') !== `/consignment/tracker/update/${consignmentId}`) return;
                            $('#statusUpdateTime, #conLastUpdate').text(data.completed_at_display || 'Not yet updated');
                            if (data.completed_at_local) $('#trackerCompletedAt').val(data.completed_at_local);
                            $select.off('change.trackerDate').on('change.trackerDate', function() {
                                $('#trackerCompletedAt').val(String($(this).val()) === String(data.stage_id) && data.completed_at_local ? data.completed_at_local : currentTime);
                            });
                            $('#currentStageName').text(data.stage_name || 'Unknown');
                            $('#currentStageDescription').text(data.stage_description || 'No details available.');
                            
                            // Set the select dropdown to the current stage
                            if (data.stage_id) {
                                $select.val(data.stage_id);
                            } else if (data.stage_description) {
                                $select.find('option').each(function() {
                                    if ($(this).text() === data.stage_description) {
                                        $(this).prop('selected', true);
                                    }
                                });
                            }
                            
                            // Hide stage loader
                            $('#currentStageLoader').addClass('d-none');
                            $('#updateTrackerBtn').prop('disabled', false);
                        },
                        error: function(error) {
                            $('#statusUpdateTime, #conLastUpdate').text('Unavailable');
                            $('#currentStageName').text('Error loading stage');
                            $('#currentStageDescription').text('Failed to load current stage details.');
                            $('#currentStageLoader').addClass('d-none');
                            $('#updateTrackerBtn').prop('disabled', false);
                        }
                    });
                },
                error: function(error) {
                    console.error('Error fetching tracking stages:', error);
                    $('#trackerStatus').html('<option value="">Error loading stages</option>');
                    $('#statusSelectLoader').addClass('d-none');
                    $('#updateTrackerBtn').prop('disabled', false);
                }
            });

            // Update modal details
            $('#conName').text($(this).data('consignee_name') || '');
            $('#modalTracking').text($(this).data('consignment_code') || '');
            $('#sourceDestination').text($(this).data('source') || '');
            $('#finalDestination').text($(this).data('destination') || '');
            
            // Set consignment ID
            $('#consignmentId').val(consignmentId);
        });

        // The import modal owns its ordinary multipart form submission. Do not
        // attach Dropzone here: it hijacks the redirect to the mapping preview.
    });
</script>
@endsection
