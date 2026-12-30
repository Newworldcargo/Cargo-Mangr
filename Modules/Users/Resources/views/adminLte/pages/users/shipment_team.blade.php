@extends('users::adminLte.layouts.master')
@section('pageTitle', $app === 'driver' ? ($adding ? 'Add driver' : 'Driver approvals') : ($adding ? 'Add Partner Agent' : 'Agents & Partners'))
@section('content')
@php
    $title = $app === 'driver' ? ($adding ? 'Add driver' : 'Driver approvals') : ($adding ? 'Add Partner Agent' : 'Agents & Partners');
    $label = $app === 'driver' ? 'driver' : 'agent';
    $roles = [0 => 'staff', 1 => 'admin', 2 => 'staff', 3 => 'branch', 4 => 'customer', 5 => 'driver', 6 => 'applicant'];
@endphp
<div class="team-page {{ $adding ? 'team-add mx-auto' : '' }}">
    @if($adding)
        <a class="d-inline-block mb-3" href="{{ $url }}"><i class="fas fa-arrow-left me-2"></i>{{ $app === 'driver' ? 'Driver approvals' : 'Agent & Partner List' }}</a>
    @endif
    @if(session('team_message'))<div class="alert alert-success">{{ session('team_message') }}</div>@endif
    @foreach($errors->all() as $error)<div class="alert alert-danger" role="alert">{{ $error }}</div>@endforeach
    @if($adding)
        @include('users::adminLte.pages.users.team_lookup', ['lookupTitle' => $title])
        @if($email)
            <div class="card"><div class="card-body">
            @if($target)
                <h4>{{ $target->name }}</h4><p class="text-muted">{{ $target->email }}</p>
                <p>This person already exists as {{ (int) $target->role === 1 ? 'an admin' : 'a '.($roles[$target->role] ?? 'registered') }} user.</p>
            @endif
            @if($last && $last->granted)
                <p>Already on the {{ $app === 'driver' ? 'driver' : 'agent' }} list. No duplicate is needed.</p>
            @elseif($target && (!$target->verified || (int) $target->role === 3))
                <p>A verified individual account is required.</p>
            @else
                <h5>{{ $target ? "Would you like to add them as a $label?" : "Create a new $label account for $email?" }}</h5>
                <p>Another authorized reviewer must approve this request. Existing passwords and admin permissions stay unchanged.</p>
                <form class="team-request" action="{{ $url }}" method="post">
                    @csrf
                    <input type="hidden" name="user_id" value="{{ $target?->id ?? 0 }}">
                    <input type="hidden" name="email" value="{{ $email }}">
                    @unless($target)
                        <label class="d-block">Full name<input class="form-control" required name="name"></label>
                        <label>New password<input class="form-control" type="password" autocomplete="new-password" name="password" required minlength="8"></label>
                        <label>Confirm password<input class="form-control" type="password" autocomplete="new-password" name="password_confirmation" required></label>
                    @endunless
                    @if($app === 'agent')
                        @if($staffBranches->isNotEmpty())
                            <label class="d-block">Agent type
                                <select class="form-control" name="engagement" id="agent-type">
                                    <option value="external">External partner</option>
                                    <option value="internal">Internal staff · float exempt</option>
                                </select>
                            </label>
                        @endif
                        <label id="partner-name" class="d-block">Partner organization or trading name
                            <input class="form-control" name="partner_organization" required maxlength="120" value="{{ $last->partner_organization ?? '' }}">
                        </label>
                    @elseif(!$driver)
                        <div class="row">
                        @foreach(['national_id'=>'National ID','responsible_name'=>'Owner name','country_code'=>'Country calling code','responsible_mobile'=>'Owner mobile without leading zero'] as $field => $caption)
                            <label class="col-md-6">{{ $caption }}<input class="form-control" name="{{ $field }}" required></label>
                        @endforeach
                        </div>
                    @endif
                    @if($app === 'driver')
                    <label class="d-block">Driver engagement
                        <select name="engagement" class="form-control" required>
                            <option value="external">External</option>
                            <option value="internal">Internal</option>
                        </select>
                    </label>
                        <p class="small text-muted">External drivers need a float plan to go online. Internal drivers are exempt.</p>
                    @else
                        <p>External partners need approved float terms before going online.</p>
                    @endif
                    <label class="d-block">Operating branch
                        <select name="branch_id" class="form-control" required>
                            <option value="">Select a branch</option>
                            @foreach($branches as $id => $name)
                                @if(!$driver || $driver->branch_id == $id)<option value="{{ $id }}" data-staff="{{ $staffBranches->contains($id) ? 1 : 0 }}">{{ $name }}</option>@endif
                            @endforeach
                        </select>
                    </label>
                    @if($staffBranches->isNotEmpty())
                        <script>
                            (() => {
                                const type = document.getElementById('agent-type');
                                const organization = document.getElementById('partner-name');
                                const branch = type.form.elements.branch_id;
                                const update = () => {
                                    const staff = type.value === 'internal';
                                    organization.classList.toggle('d-none', staff);
                                    organization.classList.toggle('d-block', !staff);
                                    organization.querySelector('input').disabled = staff;
                                    for (const option of branch.options) {
                                        option.disabled = staff && option.dataset.staff === '0';
                                        if (option.disabled && option.selected) branch.value = '';
                                    }
                                };
                                type.addEventListener('change', update);
                                update();
                            })();
                        </script>
                    @endif
                    <label class="d-block">Reason for request<input class="form-control" name="reason" required maxlength="255"></label>
                    <label class="d-block"><input type="checkbox" name="confirm_link" value="1" required> I verified this person's identity and eligibility.</label>
                    <button class="btn btn-primary" name="action" value="submit">Request {{ $label }} approval</button>
                    <a class="btn btn-light" href="{{ $url }}">Cancel</a>
                </form>
            @endif
            </div></div>
        @endif
    @endif
    @unless($adding)
    @if($member)
        @php $status = $member->team_status ?? ($member->granted ? 'approved' : 'web'); @endphp
        <div class="card">
            <div class="card-header"><h3 class="card-title">{{ $member->name }}</h3>
                <a class="btn btn-light" href="{{ $url }}">Back to list</a>
            </div>
            <div class="card-body">
            <p>{{ $member->email }} · {{ $branches[$member->branch_id] }} · {{ $app === 'driver' ? 'Driver' : ($member->partner_organization ?? 'Staff agent') }} · {{ $statuses[$status] }}</p>
            @if(!$member->granted && $can('create'))
                <form method="post" action="{{ $url }}">
                    @csrf
                    <input type="hidden" name="email" value="{{ $member->email }}">
                    <button class="btn btn-primary" name="action" value="lookup">{{ $status === 'web' ? 'Request mobile access' : 'Request reactivation' }}</button>
                </form>
            @endif
            @if($member->granted && (int) $actor->role === 1)
                <a class="btn btn-sm btn-light" href="{{ route('shipment.float', ['user'=>$member->id,'app'=>$app]) }}">Float &amp; earnings</a>
            @endif
            @if($app === 'agent' && $member->granted && $member->partner_organization && $can('edit'))
                <details><summary>Edit partnership</summary>
                    <form method="post" action="{{ $url }}">
                        @csrf
                        <input type="hidden" name="version" value="{{ $member->version }}">
                        <input type="hidden" name="email" value="{{ $member->email }}">
                        <input type="hidden" name="user_id" value="{{ $member->id }}">
                        <input type="hidden" name="branch_id" value="{{ $member->branch_id }}">
                        <label>Organization<input class="form-control" name="partner_organization" value="{{ $member->partner_organization }}" required maxlength="120"></label>
                        <label>Reason<input class="form-control" name="reason" required maxlength="255"></label>
                        <label><input type="checkbox" name="confirm_link" value="1" required> I verified the change.</label>
                        <button class="btn btn-primary" name="action" value="amend">Request approval</button>
                    </form>
                </details>
            @endif
            @if($actor->id != $member->id && $status !== 'deactivated' && ($can('suspend') || $can('delete')))
                <details><summary>Manage</summary>
                    <form method="post" action="{{ $url }}">
                        @csrf
                        <input type="hidden" name="version" value="{{ $member->version ?? 0 }}">
                        <input type="hidden" name="identity_email" value="{{ $member->email }}">
                        <input type="hidden" name="user_id" value="{{ $member->id }}">
                        <input type="hidden" name="branch_id" value="{{ $member->branch_id }}">
                        <label>Reason<input class="form-control" name="reason" required maxlength="255"></label>
                        @if($member->role == 1)<label>Your admin password<input type="password" class="form-control" name="current_password" required></label>@endif
                        <label class="d-block"><input type="checkbox" name="confirm_link" value="1" required> I confirm removal of this access.</label>
                        @if($can('suspend') && $status !== 'suspended')<button class="btn btn-warning" name="action" value="suspend">Suspend</button>@endif
                        @if($can('delete'))<button class="btn btn-danger" name="action" value="deactivate">Deactivate</button>@endif
                    </form>
                </details>
            @endif
            </div>
        </div>
    @else
    @include('users::adminLte.pages.users.team_table')
    @if($pending->total())
    <div class="card" id="team-pending">
        <div class="card-header"><h3 class="card-title">Pending approval ({{ $pending->total() }})</h3></div>
        <div class="card-body">
        @forelse($pending as $row)
            <details class="border-bottom py-2">
                <summary>{{ $row->name }} · {{ $branches[$row->branch_id] }} · {{ $row->email }}</summary>
                @if(isset($row->details['amend']))<strong>Partnership change</strong>@endif
                <p>{{ $row->details['partner_organization'] ?? ($app === 'agent' ? 'Staff agent' : 'Driver') }} · {{ $row->reason }} · Requested by #{{ $row->requested_by }}</p>
                <p>Engagement · {{ ucfirst($row->details['engagement'] ?? 'external') }}</p>
                @if($row->role == 1)<strong>Administrator account</strong>@endif
                @if($can('approve') && isset($row->details['national_id']))
                    <p>National ID {{ $row->details['national_id'] }} · {{ $row->details['responsible_name'] }} · {{ $row->details['country_code'] }} {{ $row->details['responsible_mobile'] }}</p>
                @endif
                <form method="post" action="{{ $url }}">
                    @csrf
                    <input type="hidden" name="request_id" value="{{ $row->id }}">
                    <input type="hidden" name="revision" value="{{ $row->revision }}">
                    @if($can('edit'))
                        <details><summary>Edit request</summary>
                            <label>Branch<select name="branch_id" class="form-control">
                                @foreach($branches as $id => $name)<option value="{{ $id }}" {{ $row->branch_id == $id ? 'selected' : '' }}>{{ $name }}</option>@endforeach
                            </select></label>
                            @if(isset($row->details['partner_organization']))<label>Organization<input class="form-control" name="partner_organization" value="{{ $row->details['partner_organization'] }}"></label>@endif
                            <button class="btn btn-light" name="action" value="edit">Save changes</button>
                        </details>
                    @endif
                    <label>Reason<input class="form-control" required maxlength="255" name="reason"></label>
                    @if($can('approve') && $actor->id != $row->edited_by && $actor->id != $row->requested_by && $actor->id != $row->user_id)
                        @if($row->role == 1)<label>Your admin password<input type="password" class="form-control" autocomplete="current-password" name="current_password"></label>@endif
                        <button class="btn btn-success" name="action" value="approve">Approve</button>
                        <button class="btn btn-outline-danger" name="action" value="reject">Reject</button>
                    @else
                        <span>Awaiting an independent reviewer.</span>
                    @endif
                    @if($can('delete'))<button class="btn btn-light" name="action" value="cancel">Cancel request</button>@endif
                </form>
            </details>
        @empty
            No pending requests.
        @endforelse
        {{ $pending->links() }}
        </div>
    </div>
    @endif
    @endif
    @endunless
</div>
@endsection

@if($adding || isset($member))
@section('styles')
<style>
    .team-add { max-width: 760px; }
    .team-page .card-body { overflow-wrap: anywhere; }
    .team-page label { margin-bottom: 1rem; font-weight: 600; }
    .team-page .form-control { margin-top: .35rem; font-weight: 400; }
    .team-page summary { cursor: pointer; padding: .8rem 0; font-weight: 600; }
    .team-page .btn { margin-block: .25rem; }
    @media(max-width: 575px) {
        .team-page .card-body { padding: 1.15rem; }
        .team-page label, .team-add .btn { width: 100%; }
    }
</style>
@endsection
@endif
