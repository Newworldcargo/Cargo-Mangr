@extends('cargo::adminLte.layouts.master')
@section('pageTitle', 'Parcels with contact pending')
@section('content')
<div class="container-fluid py-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
        <h3 class="mb-1">{{ $consignment->consignment_code }} · Parcels with contact pending</h3>
        <a class="btn btn-outline-secondary" href="{{ route('consignment.show', $consignment) }}">Back to consignment</a>
    </div>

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

    @if($branches->isNotEmpty())
    <form class="card" method="POST" action="{{ route('consignments.pending-parcels.store', $consignment) }}">
        @csrf
        <h4 class="card-header h5">Register a parcel without a phone number</h4>
        <div class="card-body">
            <div class="form-row">
                <label class="col-md-6 form-group">
                    Parcel code
                    <input class="form-control" name="code" value="{{ old('code') }}" maxlength="190" placeholder="Scan or enter the existing code">
                    <small class="form-text text-muted">Leave blank to generate a permanent parcel code.</small>
                </label>
                <label class="col-md-6 form-group">
                    Pickup branch
                    <select class="form-control" name="branch_id" required>
                        @foreach ($branches as $branch)
                            <option value="{{ $branch->id }}" @if((string) old('branch_id') === (string) $branch->id || (!old('branch_id') && $branch->name === $consignment->source)) selected @endif>{{ $branch->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="col-sm-6 col-lg-3 form-group">
                    Label mark
                    <input class="form-control" name="mark" value="{{ old('mark') }}" maxlength="190">
                </label>
                <label class="col-sm-6 col-lg-3 form-group">
                    Consignee name, if known
                    <input class="form-control" name="registration_name" value="{{ old('registration_name') }}" maxlength="190">
                </label>
                <label class="col-sm-6 col-lg-3 form-group">
                    Pieces
                    <input class="form-control" name="pieces" type="number" min="1" max="9999" value="{{ old('pieces', 1) }}" required>
                </label>
                <label class="col-sm-6 col-lg-3 form-group">
                    Weight (kg)
                    <input class="form-control" name="weight" type="number" min="0" max="999999" step="any" value="{{ old('weight') }}">
                </label>
            </div>
            <label class="form-group d-block">
                Goods description
                <input class="form-control" name="description" value="{{ old('description') }}" maxlength="1000">
            </label>
            <button type="submit" class="btn btn-primary">Register parcel</button>
        </div>
    </form>
    @endif

    <section class="card" aria-labelledby="pending-list">
        <div class="card-header">
            <h4 class="h5" id="pending-list">Find a pending parcel</h4>
            <form method="GET" action="{{ route('consignments.pending-parcels', $consignment) }}" class="form-inline">
                <label for="tracking" class="sr-only">Parcel code</label>
                <input class="form-control mr-2" id="tracking" name="tracking" value="{{ $tracking }}" maxlength="190" placeholder="Scan or enter parcel code">
                <button class="btn btn-outline-primary mr-2" type="submit">Find parcel</button>
                @if ($tracking !== '')
                    <a href="{{ route('consignments.pending-parcels', $consignment) }}">Show all</a>
                @endif
            </form>
        </div>
        <div class="card-body">
            <p class="text-muted">These parcels can be checked in to WMS. Collection requires a verified contact and payment.</p>
            @forelse ($parcels as $parcel)
                <details class="border rounded p-3 mb-2" @if ($tracking !== '' || (string) old('contact_parcel') === (string) $parcel->id) open @endif>
                    <summary>
                        <strong>{{ $parcel->code }}</strong>
                        @if ($parcel->warehouse_mark) · {{ $parcel->warehouse_mark }} @endif
                        @if ($parcel->reciver_name) · {{ $parcel->reciver_name }} @endif
                        <span class="badge badge-warning ml-2">Contact pending</span>
                        @if ($parcel->paid)
                            <span class="badge badge-success ml-1">Paid</span>
                        @endif
                    </summary>
                    @if (app(\Modules\Cargo\Services\ShipmentOperationAccessService::class)->canOperate(auth()->user(), $parcel, 'confirm-shipment-payment'))
                        <a class="d-inline-block mt-2" href="{{ url('admin/shipments/shipments/' . $parcel->id) }}">{{ $parcel->paid ? 'View receipt' : 'Record payment' }}</a>
                    @endif
                    <form class="mt-3" method="POST" action="{{ route('consignments.pending-parcels.contact', [$consignment, $parcel]) }}">
                        @csrf
                        <input type="hidden" name="contact_parcel" value="{{ $parcel->id }}">
                        @php($contactError = (string) old('contact_parcel') === (string) $parcel->id)
                        <div class="form-row">
                            <label class="col-md-4 form-group">
                                Verified customer name
                                <input class="form-control" name="name" value="{{ $contactError ? old('name') : $parcel->reciver_name }}" maxlength="190" required>
                            </label>
                            <label class="col-md-4 form-group">
                                Phone with country code
                                <input class="form-control" type="tel" name="phone" value="{{ $contactError ? old('phone') : '' }}" maxlength="40" required>
                            </label>
                            <label class="col-md-4 form-group">
                                Email, if available for a new customer
                                <input class="form-control" type="email" name="email" value="{{ $contactError ? old('email') : '' }}" maxlength="190">
                            </label>
                        </div>
                        <button class="btn btn-primary" type="submit">Link customer contact</button>
                    </form>
                </details>
            @empty
                <p>No parcels with contact pending found.</p>
            @endforelse
            {{ $parcels->links() }}
        </div>
    </section>
</div>
@endsection
