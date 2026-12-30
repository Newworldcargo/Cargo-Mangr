@extends('cargo::adminLte.layouts.master')

@section('pageTitle')
    {{ __('cargo::view.create_new_driver') }}
@endsection

@section('content')
    @if(app(\Modules\Users\Services\ShipmentTeam::class)->allows(auth()->user(), 'driver', 'view'))
        <a class="btn btn-light mb-3" href="{{ route('shipment.team', 'link-driver') }}">Driver approvals &amp; suspensions</a>
        @if(app(\Modules\Users\Services\ShipmentTeam::class)->allows(auth()->user(), 'driver', 'create'))
            @include('users::adminLte.pages.users.team_lookup', ['team' => 'link-driver'])
        @endif
    @endif

    <div>
        @if(auth()->user()->can('manage-branches') || $user_role == $admin )
            @if($branches->count() == 0)
            <div class="row mb-5">
                <div class=" notification alert alert-danger col-lg-8" style="margin: auto;margin-top:10px;" role="alert">
                    {{ __('cargo::view.initiate_establishment_of_branch_first_before_proceeding_create_delivery_representative') }},
                    <a class="alert-link" href="{{ route('branches.create') }}">{{ __('cargo::view.configure_now') }}</a>
                </div>
            </div>
            @endif
        @endif
    </div>
    <!--begin::Basic info-->
    <div class="card mb-5 mb-xl-10">
        <!--begin::Card header-->
        {{-- <div class="card-header border-0 cursor-pointer" role="button" data-bs-toggle="collapse" data-bs-target="#kt_account_profile_details" aria-expanded="true" aria-controls="kt_account_profile_details"> --}}
        <div class="card-header">
            <!--begin::Card title-->
            <div class="card-title m-0">
                <h3 class="fw-bolder m-0">{{ __('cargo::view.create_new_driver') }}</h3>
            </div>
            <!--end::Card title-->
        </div>
        <!--begin::Card header-->
        <!--begin::Content-->
        <div>
            <!--begin::Form-->
            <form id="kt_account_profile_details_form" class="form" action="{{ fr_route('drivers.store') }}" method="post" enctype="multipart/form-data">
                <!--begin::Card body-->
                <div class="card-body border-top p-9">
                    @include('cargo::adminLte.pages.drivers.form', ['typeForm' => 'create'])
                </div>
                @if(app()->environment('staging', 'testing'))
                    <div class="card-body">
                        <label class="d-block">Driver engagement
                        <select name="engagement" class="form-control" required>
                            <option value="external">External · float plan required before going online</option>
                            <option value="internal">Internal · float exempt</option>
                        </select>
                    </label>
                        <label>Confirm password<input type="password" class="form-control" name="password_confirmation" required minlength="8" autocomplete="new-password"></label>
                        @foreach($errors->all() as $error)<div class="text-danger">{{ $error }}</div>@endforeach
                        <label>Reason for request<input class="form-control" name="reason" required maxlength="255"></label>
                        <label><input type="checkbox" name="confirm_link" value="1" required> I verified this person's identity. Submit for independent approval.</label>
                    </div>
                @endif
                <!--end::Card body-->
                <!--begin::Actions-->
                <div class="card-footer d-flex justify-content-end py-6 px-9">
                    <a href="{{ url()->previous() }}" class="btn btn-light btn-active-light-primary me-2">@lang('view.discard')</a>
                    <button type="submit" class="btnclicky btn btn-primary" id="kt_account_profile_details_submit">{{ app()->environment('staging', 'testing') ? 'Request driver approval' : __('view.create') }}</button>
                </div>
                <!--end::Actions-->
            </form>
            <!--end::Form-->
        </div>
        <!--end::Content-->
    </div>
    <!--end::Basic info-->

@endsection
