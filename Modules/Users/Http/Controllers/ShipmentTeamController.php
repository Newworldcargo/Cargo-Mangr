<?php

namespace Modules\Users\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Entities\Driver;
use Modules\Users\Services\MobileAccess;
use Modules\Users\Services\ShipmentTeam;
use Modules\Users\Http\DataTables\ShipmentTeamDataTable;

final class ShipmentTeamController
{
    public function index(Request $request, string $team, ShipmentTeam $policy, MobileAccess $access)
    {
        $actor = $request->user();
        $app = $team === 'partners' ? 'agent' : 'driver';
        $url = route('shipment.team', $team);
        $can = fn ($action) => $policy->allows($actor, $app, $action);
        abort_unless($can('view'), 403);
        $branches = $policy->branches($actor)->pluck('name', 'id');
        $ids = $branches->keys();
        $admin = (int) $actor->role === User::ADMIN;
        $email = $target = $driver = $last = null;
        $lookupId = $app === 'driver' && $request->isMethod('get') ? session('driver_lookup') : null;
        $adding = $lookupId || $request->boolean('add') || $request->input('action') === 'lookup';
        if ($adding) abort_unless($can('create'), 403);
        if ($request->isMethod('post') || $lookupId) {
            $action = $lookupId ? 'lookup' : $request->validate(['action' => 'required|in:lookup,submit,amend,approve,reject,cancel,edit,suspend,deactivate'])['action'];
            if (in_array($action, ['approve','reject','cancel','edit'], true)) {
                $policy->review($request, $app, $action);
                return redirect($url)->with('team_message', 'Request updated.');
            }
            if (in_array($action, ['suspend','deactivate'], true)) {
                $input = $request->validate(['user_id' => 'required|integer', 'version' => 'required|integer',
                    'branch_id' => 'required|integer', 'identity_email' => 'required|email',
                    'confirm_link' => 'accepted', 'reason' => 'required|string|max:255', 'current_password' => 'nullable|string']);
                $access->decide($actor, $input['user_id'], $app, $input + ['action' => 'revoke',
                    'team_status' => $action === 'suspend' ? 'suspended' : 'deactivated'], false, true);
                return redirect($url)->with('team_message', 'Membership updated. Login preserved.');
            }
            abort_unless($can($action === 'amend' ? 'edit' : 'create'), 403);
            $email = $lookupId ? User::findOrFail($lookupId)->email : $request->validate(['email' => 'required|email|max:255'])['email'];
            $target = ShipmentTeam::lookup($email);
            if ($target) {
                abort_if(!$admin && (int) $target->role === User::ADMIN, 403);
                $last = $access->latest($target->id, $app);
                $driver = $app === 'driver' ? Driver::where('user_id', $target->id)->first() : null;
                abort_if($driver && !$ids->contains($driver->branch_id), 403);
                abort_if($last && !$ids->contains($last->branch_id), 403);
            }
            if ($action === 'submit' || $action === 'amend') {
                $request->validate(['user_id' => 'required|integer|min:0']);
                abort_unless((int) $request->user_id === (int) $target?->id, 409);
                $policy->submit($request, $app, $target);
                return redirect($url)->with('team_message', 'Pending review by another authorized user.');
            }
        }
        if ($adding) {
            $staffBranches = $app === 'agent' && $target && in_array((int) $target->role, [0,2], true)
                ? $access->branchesFor($target, 'agent')->pluck('id')->intersect($ids)
                : collect();
            if ($staffBranches->isNotEmpty() && !$access->eligibleStaffAgent($target, $staffBranches->first())) {
                $staffBranches = collect();
            }
            return response()->view('users::adminLte.pages.users.shipment_team',
                compact('team','app','url','branches','staffBranches','target','driver','email','last','can','actor','adding'))
                ->header('Cache-Control', 'private, no-store');
        }
        $latest = DB::table('mobile_access_events')->where('app', $app)->selectRaw('MAX(id)')->groupBy('user_id');
        $events = DB::table('mobile_access_events')->whereIn('id', $latest);
        $members = DB::table('users as u')->when(!$admin, fn ($q) => $q->where('u.role', '!=', 1));
        if ($app === 'driver') {
            $members->join('drivers as d', 'd.user_id', '=', 'u.id')->leftJoinSub($events, 'e', 'e.user_id', '=', 'u.id')
                ->whereIn('d.branch_id', $ids)->where(fn ($q) => $q->where('d.is_archived', 0)->orWhereNotNull('e.team_status'))
                ->select('d.branch_id', 'd.is_archived');
        } else {
            $members->joinSub($events, 'e', 'e.user_id', '=', 'u.id')->whereIn('e.branch_id', $ids)
                ->where(fn ($q) => $q->where('e.granted', true)->orWhereNotNull('e.team_status'))
                ->select('e.branch_id', 'e.partner_organization');
        }
        $members->addSelect('u.id','u.name','u.email','u.role','e.id as version','e.granted','e.team_status');
        $table = app(ShipmentTeamDataTable::class);
        if ($request->isMethod('get') && $request->has('draw')) {
            return $table->rows($request,$members,$app,$url,$admin);
        }
        $member = null;
        if ($request->has('member')) {
            $id = $request->validate(['member'=>'required|integer|min:1'])['member'];
            $member = $members->where('u.id',$id)->first() ?? abort(404);
        }
        $btn_exports = $admin || ($app === 'driver' && $actor->can('export-table-drivers')) ? ['excel','print','pdf'] : [];
        $dataTable = $table->table($app,$url,$btn_exports);
        $statuses = ShipmentTeamDataTable::STATES;
        $pending = DB::table('shipment_team_requests as r')->leftJoin('users as u', 'u.id', '=', 'r.user_id')
            ->where('r.app', $app)->where('r.status', 'pending')->whereIn('r.branch_id', $ids)
            ->when(!$admin, fn ($q) => $q->where(fn ($q) => $q->whereNull('u.role')->orWhere('u.role','!=',1)))
            ->orderBy('r.id')->paginate(10, ['r.*','u.role'], 'requests');
        foreach ($pending as $row) {
            $row->details = array_intersect_key(Crypt::decrypt($row->payload), array_flip([
                'engagement','amend','partner_organization','national_id','responsible_name','country_code','responsible_mobile',
            ]));
            unset($row->payload);
        }

        return response()->view('users::adminLte.pages.users.shipment_team',
            compact('team','app','url','branches','target','driver','email','last','pending','member','can','actor','adding',
                'dataTable','btn_exports','statuses'))
            ->header('Cache-Control', 'private, no-store');
    }
}
