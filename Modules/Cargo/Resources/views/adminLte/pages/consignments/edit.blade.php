@php
    $user_role = auth()->user()->role;
    $admin = 1;
    $branch = 3;
    $client = 4;
@endphp

@extends('cargo::adminLte.layouts.master')

@section('pageTitle')
    Edit Consignments
@endsection

@section('content')
    <!-- Tailwind CSS CDN -->
    <link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet">
    <style>
        .breadcrumb a {
            color: #ffc507;
            text-decoration: none;
        }

        .breadcrumb a:hover {
            text-decoration: underline;
        }
    </style>

    <div class="">
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb bg-light p-2 mb-0" style="font-size: 0.9rem; border-radius: 0.25rem;">
                <li class="breadcrumb-item"><a href="#">Dashboard</a></li>
                <li class="breadcrumb-item"><a href="{{ route('consignment.index') }}">Consignments</a></li>
                <li class="breadcrumb-item active" aria-current="page">Consignment - Edit</li>
            </ol>
        </nav>
    </div>
    <div class="container">
        <div class="bg-white rounded-lg shadow-lg overflow-hidden">
            <div class="bg-yellow-400 text-white px-6 py-4 flex items-center">
                <i class="fas fa-edit text-xl mr-3"></i>
                <h1 class="text-xl font-bold">Edit Consignment</h1>
            </div>
            <div class="p-6">
                @if (session('success'))
                    <p class="alert alert-success" role="status">{{ session('success') }}</p>
                @endif
                @if ($errors->any())
                    <ul class="alert alert-danger" role="alert">
                        @foreach ($errors->all() as $error)
                            <li class="ml-3">{{ $error }}</li>
                        @endforeach
                    </ul>
                @endif
                <form action="{{ route('consignment.update', $consignment->id) }}" method="POST">
                    @csrf
                    @method('PUT')

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <!-- Left Column -->
                        <div>
                            <div class="bg-white rounded-lg shadow-md overflow-hidden mb-6">
                                <div class="bg-gray-100 px-4 py-3 border-b">
                                    <h2 class="flex items-center text-gray-700 font-medium">
                                        <i class="fas fa-info-circle mr-2"></i>General Information
                                    </h2>
                                </div>
                                <div class="p-5 space-y-4">
                                    <div>
                                        <label for="consignment_code"
                                            class="block text-sm font-medium text-gray-700 mb-1">Consignment Code/ Job
                                            No</label>
                                        <div class="flex">
                                            <span
                                                class="inline-flex items-center px-3 rounded-l-md border border-r-0 border-gray-300 bg-yellow-400 text-white text-sm">
                                                <i class="fas fa-barcode"></i>
                                            </span>
                                            <input type="text" id="consignment_code" name="consignment_code"
                                                value="{{ $consignment->consignment_code }}"
                                                class="bg-gray-100 flex-1 block w-full rounded-r-md sm:text-sm border-gray-300"
                                                required>
                                        </div>
                                    </div>

                                    <div>
                                        <label for="name"
                                            class="block text-sm font-medium text-gray-700 mb-1">Name</label>
                                        <div class="flex">
                                            <span
                                                class="inline-flex items-center px-3 rounded-l-md border border-r-0 border-gray-300 bg-yellow-400 text-white text-sm">
                                                <i class="fas fa-file-signature"></i>
                                            </span>
                                            <input type="text" id="name" name="name"
                                                value="{{ $consignment->name }}"
                                                class="border-blue-500 flex-1 block w-full rounded-r-md sm:text-sm border-gray-300"
                                                required>
                                        </div>
                                    </div>

                                    <div>
                                        <label for="consignee"
                                            class="block text-sm font-medium text-gray-700 mb-1">Consignee</label>
                                        <div class="flex">
                                            <span
                                                class="inline-flex items-center px-3 rounded-l-md border border-r-0 border-gray-300 bg-yellow-400 text-white text-sm">
                                                <i class="fas fa-user"></i>
                                            </span>
                                            <input type="text" id="consignee" name="consignee"
                                                value="{{ old('consignee', $consignment->consignee) }}"
                                                class="border-blue-500 flex-1 block w-full rounded-r-md sm:text-sm border-gray-300">
                                        </div>
                                    </div>

                                    <div>
                                        <label for="mawb_num" class="block text-sm font-medium text-gray-700 mb-1">MAWB
                                            Number</label>
                                        <div class="flex">
                                            <span
                                                class="inline-flex items-center px-3 rounded-l-md border border-r-0 border-gray-300 bg-yellow-400 text-white text-sm">
                                                <i class="fas fa-plane"></i>
                                            </span>
                                            <input type="text" id="mawb_num" name="mawb_num"
                                                value="{{ old('mawb_num', $consignment->mawb_num) }}"
                                                class="border-blue-500 flex-1 block w-full rounded-r-md sm:text-sm border-gray-300">
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Right Column -->
                        <div>
                            <div class="bg-white rounded-lg shadow-md overflow-hidden mb-6">
                                <div class="bg-gray-100 px-4 py-3 border-b">
                                    <h2 class="flex items-center text-gray-700 font-medium">
                                        <i class="fas fa-route mr-2"></i>Route & Type
                                    </h2>
                                </div>
                                <div class="p-5 space-y-4">
                                    <div>
                                        <label for="source"
                                            class="block text-sm font-medium text-gray-700 mb-1">Source</label>
                                        <div class="flex">
                                            <span
                                                class="inline-flex items-center px-3 rounded-l-md border border-r-0 border-gray-300 bg-yellow-400 text-white text-sm">
                                                <i class="fas fa-map-marker-alt"></i>
                                            </span>
                                            <input type="text" id="source" name="source"
                                                value="{{ $consignment->source ?? 'China' }}"
                                                class="border-blue-500 flex-1 block w-full rounded-r-md sm:text-sm border-gray-300"
                                                required>
                                        </div>
                                    </div>

                                    <div>
                                        <label for="destination"
                                            class="block text-sm font-medium text-gray-700 mb-1">Destination</label>
                                        <div class="flex">
                                            <span
                                                class="inline-flex items-center px-3 rounded-l-md border border-r-0 border-gray-300 bg-yellow-400 text-white text-sm">
                                                <i class="fas fa-map"></i>
                                            </span>
                                            <input type="text" id="destination" name="destination"
                                                value="{{ $consignment->destination ?? 'Zambia' }}"
                                                class="border-blue-500 flex-1 block w-full rounded-r-md sm:text-sm border-gray-300"
                                                required>
                                        </div>
                                    </div>

                                    <div>
                                        <label for="cargo_type" class="block text-sm font-medium text-gray-700 mb-1">Cargo
                                            Type</label>
                                        <div class="flex">
                                            <span
                                                class="inline-flex items-center px-3 rounded-l-md border border-r-0 border-gray-300 bg-yellow-400 text-white text-sm">
                                                <i class="fas fa-shipping-fast"></i>
                                            </span>
                                            <select id="cargo_type" name="cargo_type"
                                                class="border-blue-500 flex-1 block w-full rounded-r-md sm:text-sm border-gray-300"
                                                required>
                                                <option value="sea"
                                                    {{ isset($consignment->cargo_type) && $consignment->cargo_type == 'sea' ? 'selected' : '' }}>
                                                    Sea</option>
                                                <option value="air"
                                                    {{ isset($consignment->cargo_type) && $consignment->cargo_type == 'air' ? 'selected' : '' }}>
                                                    Air</option>
                                            </select>
                                        </div>
                                    </div>

                                    <div>
                                        <label for="status"
                                            class="block text-sm font-medium text-gray-700 mb-1">Status</label>
                                        <div class="flex">
                                            <span
                                                class="inline-flex items-center px-3 rounded-l-md border border-r-0 border-gray-300 bg-yellow-400 text-white text-sm">
                                                <i class="fas fa-tasks"></i>
                                            </span>
                                            <select id="status" name="status"
                                                class="border-blue-500 flex-1 block w-full rounded-r-md sm:text-sm border-gray-300">
                                                <option value="pending"
                                                    {{ $consignment->status == 'pending' ? 'selected' : '' }}>Pending
                                                </option>
                                                <option value="dispatched"
                                                    {{ $consignment->status == 'dispatched' ? 'selected' : '' }}>Dispatched
                                                </option>
                                                <option value="in_transit"
                                                    {{ $consignment->status == 'in_transit' ? 'selected' : '' }}>In Transit
                                                </option>
                                                <option value="delivered"
                                                    {{ $consignment->status == 'delivered' ? 'selected' : '' }}>Delivered
                                                    to Main Branch</option>
                                                <option value="canceled"
                                                    {{ $consignment->status == 'canceled' ? 'selected' : '' }}>Canceled
                                                </option>
                                            </select>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Shipping Information -->
                    <div class="bg-white rounded-lg shadow-md overflow-hidden mb-6">
                        <div class="bg-gray-100 px-4 py-3 border-b">
                            <h2 class="flex items-center text-gray-700 font-medium">
                                <i class="fas fa-calendar-alt mr-2"></i>Shipping Information
                            </h2>
                        </div>
                        <div class="p-5">
                            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                                <div>
                                    <label for="eta" class="block text-sm font-medium text-gray-700 mb-1">ETA</label>
                                    <div class="flex">
                                        <span
                                            class="inline-flex items-center px-3 rounded-l-md border border-r-0 border-gray-300 bg-yellow-400 text-white text-sm">
                                            <i class="fas fa-calendar-alt"></i>
                                        </span>
                                        <input type="date" id="eta" name="eta"
                                            value="{{ old('eta', optional($consignment->eta)->toDateString()) }}"
                                            class="border-blue-500 flex-1 block w-full rounded-r-md sm:text-sm border-gray-300">
                                    </div>
                                </div>
                                <div>
                                    <label for="cargo_date" class="block text-sm font-medium text-gray-700 mb-1">Consignment Date</label>
                                    <div class="flex">
                                        <span
                                            class="inline-flex items-center px-3 rounded-l-md border border-r-0 border-gray-300 bg-yellow-400 text-white text-sm">
                                            <i class="fas fa-calendar-check"></i>
                                        </span>
                                        <input type="date" id="cargo_date" name="cargo_date"
                                            value="{{ old('cargo_date', optional($consignment->cargo_date ?: $consignment->created_at)->format('Y-m-d')) }}"
                                            class="border-blue-500 flex-1 block w-full rounded-r-md sm:text-sm border-gray-300" required>
                                    </div>
                                </div>

                                <!-- Sea-specific fields -->
                                <div
                                    class="sea-field {{ isset($consignment->cargo_type) && $consignment->cargo_type != 'sea' ? 'hidden' : '' }}">
                                    <label for="job_num" class="block text-sm font-medium text-gray-700 mb-1">Job
                                        Number</label>
                                    <div class="flex">
                                        <span
                                            class="inline-flex items-center px-3 rounded-l-md border border-r-0 border-gray-300 bg-yellow-400 text-white text-sm">
                                            <i class="fas fa-briefcase"></i>
                                        </span>
                                        <input type="text" id="job_num" name="job_num"
                                            value="{{ $consignment->job_num ?? '' }}"
                                            class="border-blue-500 flex-1 block w-full rounded-r-md sm:text-sm border-gray-300">
                                    </div>
                                </div>
                                <div
                                    class="sea-field {{ isset($consignment->cargo_type) && $consignment->cargo_type != 'sea' ? 'hidden' : '' }}">
                                    <label for="eta_dar" class="block text-sm font-medium text-gray-700 mb-1">ETA
                                        DAR</label>
                                    <div class="flex">
                                        <span
                                            class="inline-flex items-center px-3 rounded-l-md border border-r-0 border-gray-300 bg-yellow-400 text-white text-sm">
                                            <i class="fas fa-calendar-day"></i>
                                        </span>
                                        <input type="date" id="eta_dar" name="eta_dar"
                                            value="{{ old('eta_dar', optional($consignment->eta_dar)->toDateString()) }}"
                                            class="border-blue-500 flex-1 block w-full rounded-r-md sm:text-sm border-gray-300">
                                    </div>
                                </div>
                                <div
                                    class="sea-field {{ isset($consignment->cargo_type) && $consignment->cargo_type != 'sea' ? 'hidden' : '' }}">
                                    <label for="eta_nak" class="block text-sm font-medium text-gray-700 mb-1">ETA
                                        NAK</label>
                                    <div class="flex">
                                        <span
                                            class="inline-flex items-center px-3 rounded-l-md border border-r-0 border-gray-300 bg-yellow-400 text-white text-sm">
                                            <i class="fas fa-calendar-day"></i>
                                        </span>
                                        <input type="date" id="eta_nak" name="eta_nak"
                                            value="{{ old('eta_nak', optional($consignment->eta_nak)->toDateString()) }}"
                                            class="border-blue-500 flex-1 block w-full rounded-r-md sm:text-sm border-gray-300">
                                    </div>
                                </div>
                                <div
                                    class="sea-field {{ isset($consignment->cargo_type) && $consignment->cargo_type != 'sea' ? 'hidden' : '' }}">
                                    <label for="eta_lun" class="block text-sm font-medium text-gray-700 mb-1">ETA
                                        LUN</label>
                                    <div class="flex">
                                        <span
                                            class="inline-flex items-center px-3 rounded-l-md border border-r-0 border-gray-300 bg-yellow-400 text-white text-sm">
                                            <i class="fas fa-calendar-day"></i>
                                        </span>
                                        <input type="date" id="eta_lun" name="eta_lun"
                                            value="{{ old('eta_lun', optional($consignment->eta_lun)->toDateString()) }}"
                                            class="border-blue-500 flex-1 block w-full rounded-r-md sm:text-sm border-gray-300">
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-col sm:flex-row space-y-3 sm:space-y-0 sm:space-x-3 mt-6">
                        <button type="submit"
                            class="btnclicky inline-flex justify-center items-center py-2 px-6 border border-transparent shadow-sm text-base font-medium rounded-md text-white bg-green-600 hover:bg-green-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-green-500 transition duration-150 ease-in-out">
                            <i class="fas fa-save mr-2"></i>Update Consignment
                        </button>
                        <a href="{{ route('consignment.index') }}"
                            class="inline-flex justify-center items-center py-2 px-6 border border-transparent shadow-sm text-base font-medium rounded-md text-gray-700 bg-gray-200 hover:bg-gray-300 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-gray-500 transition duration-150 ease-in-out">
                            <i class="fas fa-times mr-2"></i>Cancel
                        </a>
                    </div>
                </form>
            </div>
        </div>

        <div class="bg-white rounded-lg shadow-lg overflow-hidden mt-6 mb-6">
            <div class="bg-gray-100 px-6 py-4 border-b flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <div>
                    <h2 class="text-lg font-bold text-gray-800"><i class="fas fa-boxes mr-2 text-yellow-500"></i>Shipments in this consignment</h2>
                    <p class="text-sm text-gray-600 mt-1">Edit each imported shipment, its goods, weights and pricing independently.</p>
                </div>
                <a href="{{ route('consignment.show', $consignment->id) }}" class="inline-flex items-center px-4 py-2 rounded-md bg-gray-700 text-white hover:bg-gray-800">
                    <i class="fas fa-list mr-2"></i>Detailed shipment view
                </a>
            </div>
            <div class="px-6 py-4 border-b bg-white">
                <div class="flex flex-col md:flex-row md:items-center gap-3">
                    <div class="relative flex-1">
                        <i class="fas fa-search absolute left-3 top-1/2 transform -translate-y-1/2 text-gray-400"></i>
                        <input id="consignment-shipment-search" type="search"
                            class="w-full border border-gray-300 rounded-lg pl-10 pr-10 py-3 focus:border-yellow-400 focus:ring-yellow-400"
                            placeholder="Search HAWB, customer, phone, recipient, goods or destination…"
                            autocomplete="off">
                        <button id="clear-consignment-shipment-search" type="button"
                            class="hidden absolute right-3 top-1/2 transform -translate-y-1/2 text-gray-400 hover:text-gray-700"
                            aria-label="Clear shipment search"><i class="fas fa-times"></i></button>
                    </div>
                    <div id="consignment-shipment-count" class="text-sm font-medium text-gray-600 whitespace-nowrap" aria-live="polite">
                        {{ $consignment->shipments->count() }} shipment(s)
                    </div>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-600 uppercase">HAWB</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-600 uppercase">Customer</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold text-gray-600 uppercase">Goods</th>
                            <th class="px-5 py-3 text-right text-xs font-semibold text-gray-600 uppercase">Weight</th>
                            <th class="px-5 py-3 text-right text-xs font-semibold text-gray-600 uppercase">Price</th>
                            <th class="px-5 py-3 text-right text-xs font-semibold text-gray-600 uppercase">Action</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-100">
                        @forelse($consignment->shipments as $shipment)
                            <tr class="consignment-shipment-row">
                                <td class="px-5 py-3 font-semibold text-gray-800">{{ $shipment->code }}</td>
                                <td class="px-5 py-3 text-gray-700">
                                    {{ optional($shipment->client)->name ?: $shipment->reciver_name ?: '—' }}
                                    <span class="hidden shipment-search-extra">{{ $shipment->client_phone }} {{ $shipment->client_phone_2 }} {{ $shipment->reciver_name }} {{ $shipment->reciver_phone }} {{ $shipment->reciver_phone_2 }} {{ $shipment->reciver_address }} {{ $shipment->next_destination }} {{ $shipment->dest_port }}</span>
                                </td>
                                <td class="px-5 py-3 text-gray-700">
                                    {{ $shipment->packageShipments->pluck('description')->filter()->implode(', ') ?: '—' }}
                                    <span class="block text-xs text-gray-500">{{ number_format((float) $shipment->packageShipments->sum('qty'), 2) }} piece(s)</span>
                                </td>
                                <td class="px-5 py-3 text-right text-gray-700">{{ number_format((float) $shipment->total_weight, 2) }} kg</td>
                                <td class="px-5 py-3 text-right font-semibold text-gray-800">{{ number_format((float) $shipment->shipping_cost, 2) }}</td>
                                <td class="px-5 py-3 text-right">
                                    @if(app(Modules\Cargo\Services\ShipmentOperationAccessService::class)->canOperate(auth()->user(), $shipment, 'edit-shipments'))
                                        <a href="{{ fr_route('shipments.edit', ['shipment' => $shipment->id]) }}"
                                            class="inline-flex items-center px-3 py-2 rounded-md bg-yellow-400 text-gray-900 hover:bg-yellow-500 font-semibold">
                                            <i class="fas fa-edit mr-2"></i>Edit shipment
                                        </a>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-5 py-8 text-center text-gray-500">This consignment has no shipments yet.</td></tr>
                        @endforelse
                        <tr id="consignment-shipment-no-results" class="hidden">
                            <td colspan="6" class="px-5 py-10 text-center text-gray-500">
                                <i class="fas fa-search text-2xl mb-3 block"></i>
                                No shipments match your search.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Handle cargo type change
            const cargoTypeSelect = document.getElementById('cargo_type');
            const seaFields = document.querySelectorAll('.sea-field');

            cargoTypeSelect.addEventListener('change', function() {
                if (this.value === 'sea') {
                    seaFields.forEach(field => {
                        field.classList.remove('hidden');
                        field.querySelector('input').setAttribute('required', 'required');
                    });
                } else {
                    seaFields.forEach(field => {
                        field.classList.add('hidden');
                        field.querySelector('input').removeAttribute('required');
                    });
                }
            });

            // Form validation with visual feedback
            const form = document.querySelector('form');
            form.addEventListener('submit', function(event) {
                if (!form.checkValidity()) {
                    event.preventDefault();
                    event.stopPropagation();

                    // Add visual feedback to invalid fields
                    const invalidFields = form.querySelectorAll(':invalid');
                    invalidFields.forEach(field => {
                        field.classList.add('border-red-500', 'ring-red-500');
                        field.classList.add('animate-shake');

                        field.addEventListener('input', function() {
                            this.classList.remove('border-red-500', 'ring-red-500');
                            this.classList.remove('animate-shake');
                        });

                        // Remove animation class after animation completes
                        setTimeout(() => {
                            field.classList.remove('animate-shake');
                        }, 500);
                    });
                }
            });

            const shipmentSearch = document.getElementById('consignment-shipment-search');
            const clearShipmentSearch = document.getElementById('clear-consignment-shipment-search');
            const shipmentRows = Array.from(document.querySelectorAll('.consignment-shipment-row'));
            const shipmentCount = document.getElementById('consignment-shipment-count');
            const noShipmentResults = document.getElementById('consignment-shipment-no-results');
            const normalizeSearch = value => value.toLocaleLowerCase().trim().replace(/\s+/g, ' ');

            const filterConsignmentShipments = () => {
                const query = normalizeSearch(shipmentSearch.value);
                let visible = 0;

                shipmentRows.forEach(row => {
                    const matches = query === '' || normalizeSearch(row.textContent).includes(query);
                    row.classList.toggle('hidden', !matches);
                    if (matches) visible++;
                });

                shipmentCount.textContent = query
                    ? `${visible} of ${shipmentRows.length} shipment(s)`
                    : `${shipmentRows.length} shipment(s)`;
                clearShipmentSearch.classList.toggle('hidden', query === '');
                noShipmentResults.classList.toggle('hidden', visible !== 0 || shipmentRows.length === 0);
            };

            shipmentSearch.addEventListener('input', filterConsignmentShipments);
            clearShipmentSearch.addEventListener('click', () => {
                shipmentSearch.value = '';
                filterConsignmentShipments();
                shipmentSearch.focus();
            });
        });
    </script>

    <style>
        /* Add minimal custom styles that aren't available in basic Tailwind */
        @keyframes shake {

            0%,
            100% {
                transform: translateX(0);
            }

            10%,
            30%,
            50%,
            70%,
            90% {
                transform: translateX(-5px);
            }

            20%,
            40%,
            60%,
            80% {
                transform: translateX(5px);
            }
        }

        .animate-shake {
            animation: shake 0.5s cubic-bezier(.36, .07, .19, .97) both;
        }

        /* Add some sensible form resets that Tailwind might not include by default */
        input,
        select {
            appearance: none;
            padding: 0.5rem;
        }

        /* Ensure the form layout works without relying on Tailwind's form plugin */
        input:focus,
        select:focus {
            outline: none;
            border-color: #3b82f6;
            box-shadow: 0 0 0 1px #3b82f6;
        }
    </style>
@endsection
