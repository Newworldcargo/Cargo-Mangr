<?php

namespace Modules\Users\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Services\Mobile\OperatorWallet;

/** Read-only, per membership role. Values stay in ngwee until presentation. */
final class OperatorReconciliation
{
    private const LABELS = [
        'purchase' => 'Float purchased',
        'daily' => 'Daily fees',
        'delivery' => 'Delivery fees',
        'fee_reversal' => 'Fees restored',
        'commission_pending' => 'Commission earned',
        'commission_reversal' => 'Commission reversed',
    ];

    public function __construct(private OperatorWallet $wallet) {}

    private function scoped(string $table): Builder
    {
        return DB::table($table.' as src')->where('src.user_id', $this->wallet->user)
            ->where('src.role', $this->wallet->role);
    }

    // Cases are scoped by the original entry, not by the current grant. A
    // revoked grant is history; an unrelated grant is not valid evidence.
    private function settlementCases(): Builder
    {
        return $this->scoped('operator_entries')
            ->join('operator_settlement_cases as sc','sc.entry_id','=','src.id')
            ->leftJoin('mobile_access_events as g','g.id','=','sc.grant_id')
            ->leftJoin('operator_terms as st',function ($join) {
                $join->on('st.id','=','src.terms_id')->on('st.user_id','=','src.user_id')
                    ->on('st.role','=','src.role')->where('st.status','approved');
            });
    }

    private function validSettlementSql(): string
    {
        return "(g.id IS NOT NULL AND g.user_id = src.user_id AND g.app = src.role AND g.granted = 1
            AND st.id IS NOT NULL AND (
                (src.kind = 'purchase' AND src.amount_minor > 0 AND sc.kind = 'refund')
                OR (src.kind = 'commission_pending' AND src.amount_minor > 0 AND sc.kind IN ('payout','reversal'))
                OR (src.kind IN ('delivery','daily') AND src.amount_minor < 0 AND sc.kind = 'reversal')
            ) AND (
                (sc.status = 'pending' AND sc.open_entry = src.id AND sc.reviewer IS NULL)
                OR (sc.status = 'rejected' AND sc.open_entry IS NULL AND sc.reviewer <> sc.author)
                OR (sc.status = 'approved' AND sc.open_entry = src.id AND sc.kind IN ('refund','payout') AND sc.reviewer <> sc.author)
                OR (sc.status = 'reversed' AND sc.open_entry = src.id AND sc.kind = 'reversal' AND sc.reviewer <> sc.author)
            ))";
    }

    private function expected(): Builder
    {
        $purchases = $this->scoped('operator_purchases')->where('src.status', 'credited')
            ->selectRaw("'purchase' AS kind, src.id AS source_id, src.terms_id, src.amount_minor AS amount, 'purchase:' AS prefix");

        // Use the terms captured on acceptance, even after a plan change.
        $work = $this->scoped('operator_work_terms')
            ->join('mobile_assignments as a', 'a.id', '=', 'src.assignment_id')
            ->where('a.state', 'delivered');

        $reversals = $this->settlementCases()
            ->where('sc.status', 'reversed')->whereRaw($this->validSettlementSql())
            ->selectRaw("CASE WHEN src.kind = 'commission_pending' THEN 'commission_reversal'
                ELSE 'fee_reversal' END, src.id, src.terms_id, -src.amount_minor, 'reversal:'");

        return $purchases
            ->unionAll((clone $work)->where('src.fee_minor', '>', 0)
                ->selectRaw("'delivery', src.id, src.terms_id, -CAST(src.fee_minor AS SIGNED), 'delivery:'"))
            ->unionAll((clone $work)->where('src.commission_minor', '>', 0)
                ->selectRaw("'commission_pending', src.id, src.terms_id, src.commission_minor, 'commission_pending:'"))
            ->unionAll($reversals);
    }

    private function comparisons(): Builder
    {
        $reference = DB::getDriverName() === 'sqlite' ? 'x.prefix || x.source_id' : 'CONCAT(x.prefix, x.source_id)';
        // The unique reference prevents a second posting from matching the same source.
        return DB::query()->fromSub($this->expected(), 'x')
            ->leftJoin('operator_entries as e', function ($join) use ($reference) {
                $join->on('e.reference', '=', DB::raw($reference))->on('e.kind', '=', 'x.kind')
                    ->where('e.user_id', $this->wallet->user)->where('e.role', $this->wallet->role);
            })
            ->leftJoin('operator_terms as t', function ($join) {
                $join->on('t.id', '=', 'x.terms_id')->where('t.user_id', $this->wallet->user)
                    ->where('t.role', $this->wallet->role)->where('t.status', 'approved');
            })
            ->selectRaw("x.kind, x.amount AS expected, e.id AS entry_id, $reference AS reference,
                CASE WHEN e.id IS NULL THEN 'Missing'
                     WHEN t.id IS NULL OR e.terms_id <> x.terms_id OR e.amount_minor <> x.amount THEN 'Mismatch'
                     ELSE NULL END AS issue");
    }

    private function examples(): array
    {
        $checks = $this->comparisons();
        $exceptions = DB::query()->fromSub(clone $checks, 'checks')
            ->whereNotNull('issue')->select('kind','reference','issue');
        $unlinked = $this->wallet->entries()->where('kind', '<>', 'daily')
            ->whereNotIn('id', $checks->whereNotNull('e.id')->select('e.id'))
            ->selectRaw("kind, reference, 'Unlinked' AS issue");

        return $exceptions->unionAll($unlinked)->orderBy('reference')->limit(20)->get()->all();
    }

    // Daily consent is recorded on the posting itself. Check each recorded
    // period against its original approved rate, never infer fees for absent days.
    private function daily(): object
    {
        $result = (object) ['linked'=>0, 'expected'=>0, 'missing'=>0, 'mismatched'=>0, 'examples'=>[]];
        $rows = $this->scoped('operator_entries')->where('src.kind', 'daily')
            ->leftJoin('operator_terms as t', function ($join) {
                $join->on('t.id', '=', 'src.terms_id')->on('t.role', '=', 'src.role')
                    ->on('t.user_id', '=', 'src.user_id')->where('t.status', 'approved');
            })->select(['src.id','src.amount_minor','src.reference','src.covered_until','t.rules'])
            ->lazyById(250, 'src.id', 'id');
        foreach ($rows as $row) {
            $rules = json_decode($row->rules ?? '{}', true);
            $fee = ($rules['mode'] ?? null) === 'daily' ? (int) ($rules['fee'] ?? 0) : 0;
            $result->linked++;
            $result->expected -= $fee;
            $end = $row->covered_until ? strtotime($row->covered_until.' UTC') : false;
            if ($fee <= 0 || (int) $row->amount_minor !== -$fee || !$end
                || $row->reference !== "daily:{$this->wallet->user}:{$this->wallet->role}:$end") {
                $result->mismatched++;
                if (count($result->examples) < 20) {
                    $result->examples[] = (object) ['kind'=>'daily', 'reference'=>$row->reference, 'issue'=>'Mismatch'];
                }
            }
        }
        return $result;
    }

    public function report(array $summary): array
    {
        $posted = $this->wallet->entries()->selectRaw('kind, COUNT(*) AS entries, SUM(amount_minor) AS amount')
            ->groupBy('kind')->get()->keyBy('kind');
        $sources = DB::query()->fromSub($this->comparisons(), 'checks')
            ->groupBy('kind')->selectRaw("kind, COUNT(entry_id) AS linked, SUM(expected) AS expected,
                COUNT(*) - COUNT(entry_id) AS missing,
                SUM(CASE WHEN issue = 'Mismatch' THEN 1 ELSE 0 END) AS mismatched")
            ->get()->keyBy('kind');
        if (isset($posted['daily'])) $sources->put('daily', $this->daily());

        $rows = [];
        $issues = 0;
        foreach (self::LABELS + $posted->keys()->mapWithKeys(fn ($key) => [$key => 'Unknown entry'])->all() as $kind => $label) {
            $source = $sources->get($kind);
            $entries = (int) ($posted[$kind]->entries ?? 0);
            $missing = (int) ($source->missing ?? 0);
            $mismatched = (int) ($source->mismatched ?? 0);
            $unlinked = $entries - (int) ($source->linked ?? 0);
            $issues += $missing + $mismatched + $unlinked;
            $rows[$kind] = compact('label','entries','missing','mismatched','unlinked') + [
                'posted' => (int) ($posted[$kind]->amount ?? 0),
                'expected' => (int) ($source->expected ?? 0),
            ];
        }

        $float = $rows['purchase']['posted'] + $rows['delivery']['posted']
            + $rows['daily']['posted'] + $rows['fee_reversal']['posted'];
        $commission = $rows['commission_pending']['posted'] + $rows['commission_reversal']['posted'];
        $available = $float - ($summary['reservedMinor'] ?? 0);
        $balanceWarning = $available < 0 || $commission < 0
            || $available !== ($summary['availableMinor'] ?? 0)
            || $commission !== ($summary['pendingCommissionMinor'] ?? 0);

        $approved = $this->settlementCases()->where('sc.status', 'approved')
            ->whereRaw($this->validSettlementSql())->groupBy('sc.kind')
            ->selectRaw('sc.kind, SUM(src.amount_minor) AS amount')->pluck('amount','kind')->all();
        $invalidCases = $this->settlementCases()
            ->whereRaw('CASE WHEN '.$this->validSettlementSql().' THEN 0 ELSE 1 END = 1');
        $settlementIssues = (clone $invalidCases)->count();
        $issues += $settlementIssues;
        $purchases = $this->scoped('operator_purchases')->whereIn('status', ['pending','review'])
            ->groupBy('status')->selectRaw('status, COUNT(*) AS entries, SUM(amount_minor) AS amount')->get()->keyBy('status');

        $examples = $invalidCases->orderBy('sc.id')->limit(20)->selectRaw(
            "src.kind, src.reference, 'Invalid settlement case' AS issue")->get()->all();
        $examples = array_slice(array_merge($examples, $sources->get('daily')->examples ?? []),0,20);
        if ($issues > count($examples) && count($examples) < 20) {
            $examples = array_slice(array_merge($examples, $this->examples()), 0, 20);
        }

        return compact('rows','issues','settlementIssues','examples','float','commission','balanceWarning','approved','purchases');
    }
}
