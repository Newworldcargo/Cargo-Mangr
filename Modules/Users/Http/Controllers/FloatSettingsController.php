<?php

namespace Modules\Users\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Services\Mobile\{Operator, OperatorWallet, OperatorSettlement};
use Modules\Users\Services\MobileAccess;
use Modules\Users\Services\OperatorReconciliation;
use Illuminate\Validation\ValidationException;

final class FloatSettingsController
{
    public function index(Request $request, MobileAccess $access)
    {
        $actor = $request->user();
        $access->authorize($actor);
        $input = $request->validate(['user'=>'required|integer|min:1','app'=>'required|in:agent,driver']);
        $id = (int) $input['user'];
        $role = $input['app'];
        $query = fn () => DB::table('operator_terms')->where('user_id',$id)->where('role',$role);
        if ($request->isMethod('post')) {
            abort_if($actor->id == $id,403);
            $action = $request->validate(['action'=>'required|in:propose,approve,reject,submit_case,approve_case,reject_case'])['action'];
            DB::transaction(function () use ($request,$actor,$id,$role,$action,$query) {
                $operator = Operator::current($id,$role);
                $wallet = new OperatorWallet($operator);
                if (str_ends_with($action,'_case')) {
                    OperatorSettlement::decide($request,$wallet,$operator->grant->id,$actor->id,$action);
                    return;
                }
                $pending = $query()->where('status','pending')->lockForUpdate()->first();
                if ($action === 'propose') {
                    abort_if($pending,409,'Review the pending change first.');
                    $request->validate(['reason'=>'required|string|max:255','previous'=>'required|integer','grant'=>'required|integer']);
                    abort_unless($request->previous == ($wallet->terms->id ?? 0) && $request->grant == $operator->grant->id,409);
                    $rules = $this->rules($request, $operator);
                    $query()->insert(['user_id'=>$id,'role'=>$role,'grant_id'=>$operator->grant->id,
                        'previous'=>$request->previous,'rules'=>json_encode($rules, JSON_THROW_ON_ERROR),'author'=>$actor->id,
                        'status'=>'pending','reason'=>$request->reason,'created_at'=>now(),'updated_at'=>now()]);
                    return;
                }
                $request->validate(['proposal'=>'required|integer']);
                abort_unless($pending && $pending->id == $request->proposal,409);
                if ($action === 'approve') {
                    abort_if($actor->id == $pending->author,403);
                    abort_unless($pending->grant_id == $operator->grant->id && $pending->previous == ($wallet->terms->id ?? 0),409);
                    DB::table('mobile_availability')->where('grant_id',$operator->grant->id)->update([
                        'available'=>false,'revision'=>DB::raw('revision + 1'),'updated_at'=>now(),'relayed_at'=>null]);
                }
                $query()->where('id',$pending->id)->update(['status'=>$action === 'approve' ? 'approved' : 'rejected',
                    'reviewer'=>$actor->id,'updated_at'=>now()]);
            },3);
            return redirect()->route('shipment.float',$input)->with('saved', true);
        }
        $operator = Operator::current($id,$role);
        // A single snapshot keeps a concurrent credit or delivery from appearing half posted.
        $data = DB::transaction(function () use ($operator, $query, $role, $id) {
            $wallet = new OperatorWallet($operator);
            $summary = $wallet->summary();
            $reconciliation = (new OperatorReconciliation($wallet))->report($summary);
            $pending = $query()->where('status','pending')->first();
            $statement = $wallet->entries()->latest('id')->paginate(20,['*'],'ledger')->withQueryString();
            $cases = DB::table('operator_settlement_cases')->whereIn('entry_id',$statement->pluck('id'))
                ->latest('created_at')->get()->groupBy('entry_id');
            $reviews = DB::table('operator_purchases')->where(['user_id'=>$id,'role'=>$role,'status'=>'review'])->get();
            $history = $query()->latest('id')->limit(20)->get();
            return compact('wallet','summary','reconciliation','pending','statement','cases','reviews','history');
        });
        return response()->view('users::adminLte.pages.users.float', $data + compact('operator','actor'))
            ->header('Cache-Control','private, no-store');
    }

    private function rules(Request $request, Operator $operator): array
    {
        $amount = 'required|integer|between:0,100000000';
        $r = $request->validate([
            'engagement'=>'required|in:internal,external','mode'=>'required|in:exempt,balance,fixed,percentage,daily',
            'minimum'=>$amount,'fee'=>$amount,'fee_bps'=>'required|integer|between:0,10000',
            'commission'=>$amount,'commission_bps'=>'required|integer|between:0,10000',
            'cutoff'=>'required|date_format:H:i','alert'=>$amount,'topup_min'=>'required|integer|between:1,100000000',
            'topup_max'=>'required|integer|gte:topup_min|max:100000000',
        ]);
        foreach (array_diff(array_keys($r),['engagement','mode','cutoff']) as $field) $r[$field] = (int) $r[$field];
        $internal = $r['engagement'] === 'internal';
        if (isset($operator->grant->engagement) && $r['engagement'] !== $operator->grant->engagement) {
            throw ValidationException::withMessages(['engagement'=>'Use the engagement approved on this membership.']);
        }
        if ($operator->grant->app === 'agent' && $internal === (bool) $operator->grant->partner_organization) {
            throw ValidationException::withMessages(['engagement'=>'Staff agents are internal. Partner agents are external.']);
        }
        if ($internal !== ($r['mode'] === 'exempt') || ($internal && $r['minimum'])
            || ($r['mode'] === 'balance' && !$r['minimum'])
            || (in_array($r['mode'],['fixed','daily'],true) !== (bool) $r['fee'])
            || (($r['mode'] === 'percentage') !== (bool) $r['fee_bps'])
            || ($r['mode'] === 'percentage' && !$r['minimum'])
            || ($r['commission'] && $r['commission_bps'])) {
            throw ValidationException::withMessages(['mode'=>'Choose one fee and one commission method. Set unused rates to zero. Internal staff are exempt. Balance and percentage plans require a positive minimum.']);
        }
        return $r;
    }
}
