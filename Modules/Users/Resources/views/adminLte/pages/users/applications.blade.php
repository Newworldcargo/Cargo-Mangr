@extends('users::adminLte.layouts.master')
@section('pageTitle', 'Mobile applications')
@section('content')
<div class="container py-4">
    <a href="{{ route('users.mobile-access') }}">← App access</a>
    <h1>Mobile applications</h1>
    @if(session('reviewed'))<p role="status">Decision saved.</p>@endif
    @foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
    @forelse($rows as $row)
        <div class="card mb-3"><div class="card-body">
            <h2>{{ ucfirst($row->app) }} · {{ $row->kind }} · {{ str_replace('_', ' ', $row->status) }}</h2>
            <a href="{{ route('users.mobile-access', ['identity' => $row->user_id]) }}">{{ $row->name }} · {{ $row->email }}</a>
            <p>{{ $row->phone_verified_at ? 'Applicant phone verified' : ($row->email_binding ? 'Staging inbox confirmed. Phone unverified.' : 'Verification required') }}</p>
            @foreach($row->documents as $kind)
                <a class="btn btn-link" href="{{ route('users.applications.document', [$row->id, $kind]) }}">Download {{ $kind }}</a>
            @endforeach
            <dl>
                @foreach($row->details as $key => $value)
                    <dt>{{ ['responsible_name' => 'Owner name', 'responsible_mobile' => 'Owner mobile'][$key] ?? ucfirst(str_replace('_', ' ', $key)) }}</dt><dd>{{ $value }}</dd>
                @endforeach
            </dl>
            <form method="post" action="{{ route('users.applications.review', $row->id) }}">
                @csrf
                <input type="hidden" name="version" value="{{ $row->version }}">
                <input type="hidden" name="access_version" value="{{ $row->accessVersion }}">
                <label>Branch for approval
                    <select class="form-control" name="branch_id">
                        <option value="">Choose branch</option>
                        @foreach($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach
                    </select>
                </label>
                <label><input type="checkbox" name="confirm_link" value="1"> I verified the identity, affiliation and branch for approval.</label>
                <label class="d-block">Reason (visible to applicant for all decisions except approval)
                    <input class="form-control" name="reason" required maxlength="255">
                </label>
                @foreach(['under_review'=>'Start review','changes_requested'=>'Request changes','rejected'=>'Reject','approved'=>'Approve access'] as $decision => $label)
                    @if($row->status !== $decision)
                        <button class="btn btn-outline-primary" name="decision" value="{{ $decision }}">{{ $label }}</button>
                    @endif
                @endforeach
            </form>
        </div></div>
    @empty
        <p>No applications awaiting review.</p>
    @endforelse
    {{ $rows->links() }}
</div>
@endsection
