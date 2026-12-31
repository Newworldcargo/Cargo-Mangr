<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use Modules\CustomerPortalApi\Services\StagingCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Cargo\Services\Mobile\{Operator, OperatorWallet};
use Modules\CustomerPortalApi\Services\{LipilaGateway, PaymentAttemptGuard};

final class OperatorWalletController
{
    private function sandbox(): bool
    {
        return app()->environment('staging','testing') && config('lipila.base_url') === 'https://api.lipila.dev'
            && parse_url((string) config('lipila.callback_url'), PHP_URL_HOST) === 'staging.newworldcargo.com'
            && parse_url((string) config('lipila.callback_url'), PHP_URL_SCHEME) === 'https';
    }

    private function response(array $data)
    {
        return response()->json(['data'=>$data])->header('Cache-Control','private, no-store');
    }

    public function show(Request $request, string $role, LipilaGateway $gateway)
    {
        $wallet = new OperatorWallet(Operator::session($request,$role));
        $liveGateway = StagingCollection::forUser($role, $wallet->user);
        $state = $wallet->summary();
        $page = $request->validate(['before'=>'sometimes|integer|min:1','limit'=>'sometimes|integer|between:1,50']);
        $limit = (int) ($page['limit'] ?? 50);
        $entries = $wallet->statement($page['before'] ?? null, $limit + 1);
        $more = $entries->count() > $limit;
        $entries = $entries->take($limit)->values();
        $open = DB::table('operator_purchases')->where(['user_id'=>$wallet->user,'role'=>$role])
            ->whereIn('status',['pending','review'])->orderBy('created_at')->orderBy('id')
            ->get(['id','amount_minor as amountMinor','status','created_at as createdAt']);
        return $this->response($state + ['entries'=>$entries,'nextBefore'=>$more ? $entries->last()->id : null,
            'pendingPurchase'=>$open->firstWhere('status','pending'),
            'reviewPurchases'=>$open->where('status','review')->values(),
            'purchasesEnabled'=>$open->isEmpty() && $this->sandbox()
                && ($liveGateway ?? $gateway)->ready() && $wallet->terms
                && $state['mode'] !== 'exempt' && $state['reasonCode'] !== 'TERMS_REVIEW']);
    }

    public function purchase(Request $request, string $role, LipilaGateway $gateway)
    {
        $actor = Operator::session($request,$role);
        $gateway = StagingCollection::forUser($role, $actor->user->id) ?? $gateway;
        abort_unless(is_int($request->input('amountMinor')) || is_string($request->input('amountMinor')),422);
        $request->merge(['phone'=>LipilaGateway::normalizePhone($request->input('phone'))]);
        $input = $request->validate(LipilaGateway::collectionInputRules('mobile-money') + [
            'amountMinor'=>'required|integer|min:1|max:100000000','requestId'=>'required|uuid']);
        [$purchase,$new] = DB::transaction(function () use ($request,$input,$role,$gateway) {
            $op = Operator::session($request,$role);
            $wallet = new OperatorWallet($op);
            $key = ['user_id'=>$wallet->user,'role'=>$role,'request_id'=>strtolower($input['requestId'])];
            $hash = hash_hmac('sha256',$input['phone'].':'.$input['amountMinor'],config('app.key'));
            $old = DB::table('operator_purchases')->where($key)->first();
            if ($old) {
                abort_unless(hash_equals($old->fingerprint,$hash),409,'PURCHASE_MISMATCH');
                return [$old,false];
            }
            $open = DB::table('operator_purchases')->where(['user_id'=>$wallet->user,'role'=>$role]);
            abort_if((clone $open)->where('status','review')->exists(),409,'PURCHASE_REVIEW');
            abort_if($open->where('status','pending')->exists(),409,'PURCHASE_PENDING');
            abort_unless($this->sandbox() && $gateway->ready(),503,'PURCHASE_DISABLED');
            abort_unless($wallet->terms && $wallet->terms->grant_id == $op->grant->id && $wallet->rules['mode'] !== 'exempt',409);
            abort_unless($input['amountMinor'] >= $wallet->rules['topup_min'] && $input['amountMinor'] <= $wallet->rules['topup_max'],422);
            $row = $key + ['id'=>(string) Str::uuid(),'terms_id'=>$wallet->terms->id,'amount_minor'=>$input['amountMinor'],
                'fingerprint'=>$hash,'status'=>'pending','created_at'=>now(),'updated_at'=>now()];
            if ($gateway instanceof StagingCollection) {
                $gateway->reserve($row['id'], $row['amount_minor']);
            }
            DB::table('operator_purchases')->insert($row);
            return [(object) $row,true];
        },3);
        if ($new) {
            try {
                $gateway->collect(['referenceId'=>$purchase->id,'amount'=>$purchase->amount_minor / 100,
                    'currency'=>'ZMW','accountNumber'=>$input['phone'],'narration'=>'NWC operator float']);
            } catch (\Throwable $e) {
                // A timeout can follow collection. Never automatically repeat a payment request.
                logger()->warning('Float purchase awaiting verification', ['purchase'=>$purchase->id]);
            }
        }
        return $this->response(['id'=>$purchase->id,'status'=>$purchase->status]);
    }

    public function verify(Request $request, string $role, string $id, LipilaGateway $gateway)
    {
        $op = Operator::session($request,$role);
        $key = ['id'=>$id,'user_id'=>$op->user->id,'role'=>$role];
        $row = DB::table('operator_purchases')->where($key)->first() ?? abort(404);
        if ($row->status !== 'pending') return $this->response(['id'=>$id,'status'=>$row->status]);
        $gateway = StagingCollection::forReference($row->id, $role) ?? $gateway;
        abort_unless($this->sandbox() && $gateway->configured(),503);
        try {
            $data = $gateway->status($row->id);
        } catch (\Throwable $e) {
            abort(503,'Verification temporarily unavailable.');
        }
        if (!in_array($data['status'] ?? null,['Successful','Failed'],true)) {
            return $this->response(['id'=>$id,'status'=>'pending']);
        }
        $status = DB::transaction(function () use ($key,$request,$role,$data) {
            Operator::session($request,$role);
            $row = DB::table('operator_purchases')->where($key)->lockForUpdate()->first() ?? abort(404);
            if ($row->status !== 'pending') return $row->status;
            $match = ($data['referenceId'] ?? null) === $row->id && ($data['type'] ?? null) === 'Collection'
                && ($data['currency'] ?? null) === 'ZMW' && PaymentAttemptGuard::minorUnits($data['amount'] ?? null) === (int) $row->amount_minor;
            $status = !$match ? 'review' : ($data['status'] === 'Successful' ? 'credited' : 'failed');
            if ($status === 'credited') {
                DB::table('operator_entries')->insert(['user_id'=>$row->user_id,'role'=>$role,'terms_id'=>$row->terms_id,
                    'kind'=>'purchase','amount_minor'=>$row->amount_minor,'reference'=>'purchase:'.$row->id,'created_at'=>now()]);
            }
            DB::table('operator_purchases')->where($key)->update(['status'=>$status,'updated_at'=>now()]);
            return $status;
        },3);
        return $this->response(['id'=>$id,'status'=>$status]);
    }
}
