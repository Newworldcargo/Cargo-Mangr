@extends('users::adminLte.layouts.master')
@section('pageTitle', 'App access')
@section('content')
<div class="container py-4">
    <a href="{{ route('users.index') }}">← Users</a>
    <h1 class="mt-3">App access</h1>
    @if(Route::has('users.applications'))
        <a href="{{ route('users.applications') }}">Review mobile applications</a>
    @endif
    <p>Find an existing login. App access leaves account type, password and dispatch permissions unchanged.</p>
    @if(session('access_saved'))<div class="alert alert-success">Access decision saved.</div>@endif
    @foreach($errors->all() as $error)<div class="alert alert-danger" role="alert">{{ $error }}</div>@endforeach
    <form method="post" action="{{ route('users.mobile-access') }}" class="mb-4">
        @csrf
        <label for="identity">User ID or exact email</label>
        <div class="input-group">
            <input id="identity" name="identity" class="form-control" required maxlength="255" value="{{ $target?->id }}">
            <button class="btn btn-primary">Find user</button>
        </div>
    </form>
    @if($target)
        <h2>{{ $target->name }} · #{{ $target->id }}</h2>
        <p>{{ $target->email }} · {{ $target->verified ? 'Verified' : 'Verification required' }}</p>
        <div class="row">
        @foreach($apps as $app => $state)
            <div class="col-lg-6 mb-3"><div class="card h-100"><div class="card-body">
                <h3>{{ ucfirst($app) }} · {{ $state['active'] ? 'Active' : 'Inactive' }}</h3>
                <p>{{ $app === 'agent' ? 'Internal agents require active staff and an assigned branch.' : 'Uses the linked driver profile and its branch.' }}</p>
                @if($target->id !== auth()->id())
                <form method="post" action="{{ route('users.mobile-access.store', [$target->id, $app]) }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $state['version'] }}">
                    @if(!$state['active'] && !$state['granted'] && $target->verified && in_array((int) $target->role, $app === 'agent' ? [0,2] : [0,2,4,5,6], true) && $state['branches']->isNotEmpty())
                        <label for="{{ $app }}-branch">Operating branch</label>
                        <select id="{{ $app }}-branch" class="form-control mb-2" name="branch_id" required>
                            <option value="">Select a branch</option>
                            @foreach($state['branches'] as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach
                        </select>
                        @if($app === 'driver' && $needsDriver)
                            @foreach(['national_id'=>'National ID','country_code'=>'Country calling code','responsible_mobile'=>'Owner mobile','responsible_name'=>'Owner name'] as $field => $label)
                                <label for="{{ $field }}">{{ $label }}</label>
                                <input class="form-control mb-2" id="{{ $field }}" name="{{ $field }}" required>
                            @endforeach
                            <label><input type="checkbox" name="confirm_link" value="1" required> I verified eligibility. Create a Driver profile linked to this login.</label>
                        @endif
                        @php($action = 'grant')
                    @elseif($state['active'] || $state['granted'])
                        @php($action = 'revoke')
                    @else
                        <p>Check account eligibility and branch assignments before granting access.</p>
                        @php($action = null)
                    @endif
                    @if($action)
                        <label class="d-block mt-3" for="{{ $app }}-reason">Reason for decision</label>
                        <input id="{{ $app }}-reason" class="form-control mb-3" name="reason" maxlength="255" required>
                        <button class="btn {{ $action === 'grant' ? 'btn-primary' : 'btn-outline-danger' }}" name="action" value="{{ $action }}">{{ ucfirst($action) }} {{ ucfirst($app) }} access</button>
                    @endif
                </form>
                @endif
            </div></div></div>
        @endforeach
        </div>
        @if(!$apps['agent']['active'] && !$apps['agent']['granted'] && $target->verified && in_array((int) $target->role, [0,2,4,5,6], true))
            <details class="mb-4">
                <summary>Grant external partner access</summary>
                <form method="post" action="{{ route('users.mobile-access.store', [$target->id, 'agent']) }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $apps['agent']['version'] }}">
                    <label>Partner organization <input class="form-control" name="partner_organization" required maxlength="120"></label>
                    <label>Branch
                        <select class="form-control" name="branch_id" required>
                            <option value="">Select a branch</option>
                            @foreach($partnerBranches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach
                        </select>
                    </label>
                    <label>Reason <input class="form-control" name="reason" required maxlength="255"></label>
                    <label><input type="checkbox" name="confirm_link" value="1" required> I verified this external partnership.</label>
                    <button class="btn btn-primary" name="action" value="grant">Grant partner Agent access</button>
                </form>
            </details>
        @endif
        <h3>Recent decisions</h3>
        <div class="table-responsive"><table class="table">
            <thead><tr><th>Time</th><th>App</th><th>Decision</th><th>Branch ID</th><th>Admin ID</th><th>Reason</th></tr></thead>
            <tbody>
            @forelse($history as $row)
                <tr><td>{{ $row->created_at }}</td><td>{{ ucfirst($row->app) }}</td><td>{{ $row->granted ? 'Granted' : 'Revoked' }}</td><td>{{ $row->branch_id }}</td><td>{{ $row->actor_id }}</td><td>{{ $row->reason }}</td></tr>
            @empty
                <tr><td colspan="6">No decisions recorded.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    @endif
</div>
@endsection
