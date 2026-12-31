<?php

namespace Modules\Cargo\Services\Mobile;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\CustomerPortalApi\Services\{LipilaGateway, PaymentAttemptGuard, StagingCollection};

final class OperatorPurchaseVerifier
{
    // A callback never supplies the amount, operator or payment outcome.
    public function live(string $reference, StagingCollection $gateway): string
    {
        $record = DB::table('staging_live_collections')->where('reference', $reference)
            ->whereIn('role', ['agent', 'driver'])->first() ?? abort(404);
        $purchase = DB::table('operator_purchases')->where([
            'id' => $reference, 'role' => $record->role, 'user_id' => $record->user_id,
            'amount_minor' => $record->amount_minor,
        ])->first() ?? abort(409);
        return $this->verify($purchase, $gateway);
    }

    public function verify(object $purchase, LipilaGateway $gateway, ?Request $request = null): string
    {
        if ($purchase->status !== 'pending') return $purchase->status;
        $lock = Cache::lock('operator-verify-'.$purchase->id, 30);
        if (!$lock->get()) return 'pending';
        try {
            if ($gateway instanceof StagingCollection) {
                abort_unless(DB::table('staging_live_collections')->where([
                    'reference' => $purchase->id, 'role' => $purchase->role,
                    'user_id' => $purchase->user_id, 'amount_minor' => $purchase->amount_minor,
                ])->exists(), 409);
            }
            try {
                $data = $gateway->status($purchase->id);
            } catch (\Throwable $e) {
                abort(503, 'Verification temporarily unavailable.');
            }
            if (!in_array($data['status'] ?? null, ['Successful', 'Failed'], true)) return 'pending';

            return DB::transaction(function () use ($request, $purchase, $data) {
                if ($request) {
                    $operator = Operator::session($request, $purchase->role);
                    abort_unless($operator->user->id == $purchase->user_id, 403);
                } else {
                    // A suspended operator can still receive a previously paid balance.
                    // This does not grant access or change availability.
                    DB::table('users')->where('id', $purchase->user_id)->lockForUpdate()->first() ?? abort(409);
                }
                $row = DB::table('operator_purchases')->where([
                    'id' => $purchase->id, 'user_id' => $purchase->user_id, 'role' => $purchase->role,
                    'terms_id' => $purchase->terms_id, 'amount_minor' => $purchase->amount_minor,
                ])->lockForUpdate()->first() ?? abort(409);
                if ($row->status !== 'pending') return $row->status;
                $match = ($data['referenceId'] ?? null) === $row->id && ($data['type'] ?? null) === 'Collection'
                    && ($data['currency'] ?? null) === 'ZMW'
                    && PaymentAttemptGuard::minorUnits($data['amount'] ?? null) === (int) $row->amount_minor;
                $status = !$match ? 'review' : ($data['status'] === 'Successful' ? 'credited' : 'failed');
                if ($status === 'credited') {
                    DB::table('operator_entries')->insert([
                        'user_id' => $row->user_id, 'role' => $row->role, 'terms_id' => $row->terms_id,
                        'kind' => 'purchase', 'amount_minor' => $row->amount_minor,
                        'reference' => 'purchase:'.$row->id, 'created_at' => now(),
                    ]);
                }
                DB::table('operator_purchases')->where('id', $row->id)->update(['status' => $status, 'updated_at' => now()]);
                return $status;
            }, 3);
        } finally {
            $lock->release();
        }
    }
}
