<?php

namespace Modules\Cargo\Services\Mobile;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Called by the protected float controller under the operator identity lock. */
final class OperatorSettlement
{
    public const OPTIONS = [
        'purchase'=>['refund'],
        'commission_pending'=>['payout','reversal'],
        'delivery'=>['reversal'],
        'daily'=>['reversal'],
    ];

    public static function validSource(object $entry, string $kind): bool
    {
        return in_array($kind,self::OPTIONS[$entry->kind] ?? [],true)
            && (in_array($entry->kind,['purchase','commission_pending'],true)
                ? $entry->amount_minor > 0 : $entry->amount_minor < 0);
    }

    private static function validTerms(OperatorWallet $wallet, object $entry): bool
    {
        return DB::table('operator_terms')->where('id',$entry->terms_id)->where('user_id',$wallet->user)
            ->where('role',$wallet->role)->where('status','approved')->exists();
    }

    public static function decide(Request $request, OperatorWallet $wallet, int $grant, int $actor, string $action): void
    {
        $input = $request->validate(['entry'=>'required|integer|min:1']);
        $entry = $wallet->entries()->where('id',$input['entry'])->lockForUpdate()->first() ?? abort(404);
        $cases = DB::table('operator_settlement_cases');
        if ($action === 'submit_case') {
            $data = $request->validate(['grant'=>'required|integer','kind'=>'required|string','reason'=>'required|string|max:255']);
            abort_unless($data['grant'] == $grant,409);
            abort_unless(self::validSource($entry,$data['kind']) && self::validTerms($wallet,$entry),422);
            abort_unless(trim($data['reason']) !== '',422);
            abort_if((clone $cases)->where('open_entry',$entry->id)->exists(),409);
            $cases->insert(['id'=>(string) Str::uuid(),'grant_id'=>$grant,'entry_id'=>$entry->id,
                'open_entry'=>$entry->id,'status'=>'pending','kind'=>$data['kind'],'reason'=>$data['reason'],
                'author'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            return;
        }

        $id = $request->validate(['case'=>'required|uuid'])['case'];
        $case = $cases->where('id',$id)->where('entry_id',$entry->id)->where('open_entry',$entry->id)->lockForUpdate()->first() ?? abort(404);
        abort_unless($case->status === 'pending',409);
        abort_if($actor == $case->author,403);
        $status = 'rejected';
        if ($action === 'approve_case') {
            abort_unless($case->grant_id == $grant && self::validSource($entry,$case->kind) && self::validTerms($wallet,$entry),409);
            // Cash settlements stop at review. Never send provider instructions.
            $status = 'approved';
            if ($case->kind === 'reversal') {
                $commission = $entry->kind === 'commission_pending';
                abort_unless($commission ? $entry->amount_minor > 0 : $entry->amount_minor < 0,409);
                $wallet->entries()->insert(['user_id'=>$wallet->user,'role'=>$wallet->role,
                    'terms_id'=>$entry->terms_id,'amount_minor'=>-$entry->amount_minor,
                    'kind'=>$commission ? 'commission_reversal' : 'fee_reversal',
                    'reference'=>'reversal:'.$entry->id,'created_at'=>now()]);
                $status = 'reversed';
            }
        }
        $cases->update(['status'=>$status,'reviewer'=>$actor,'updated_at'=>now(),
            'open_entry'=>$status === 'rejected' ? null : $entry->id]);
    }
}
