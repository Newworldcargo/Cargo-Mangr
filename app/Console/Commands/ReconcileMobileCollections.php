<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Cargo\Services\Mobile\OperatorPurchaseVerifier;
use Modules\CustomerPortalApi\Models\PortalPaymentIntent;
use Modules\CustomerPortalApi\Services\{LipilaPayments, StagingCollection};

final class ReconcileMobileCollections extends Command
{
    protected $signature = 'payments:reconcile-mobile {--report : Show counts only, without contacting Lipila}';
    protected $description = 'Check existing staging collection references after missed notifications';

    public function handle(): int
    {
        if (!StagingCollection::active()) {
            $this->warn('Staging live mobile collections are not configured.');
            return 0;
        }
        if ($this->option('report')) {
            $rows = DB::table('staging_live_collections as c')
                ->leftJoin('operator_purchases as p', function ($join) {
                    $join->on('p.id', '=', 'c.reference')->on('p.role', '=', 'c.role')
                        ->on('p.user_id', '=', 'c.user_id')->on('p.amount_minor', '=', 'c.amount_minor');
                })
                ->leftJoin('customer_portal_payment_intents as i', function ($join) {
                    $join->on('i.intent_id', '=', 'c.reference')->where('c.role', 'customer')
                        ->where('i.provider_environment', StagingCollection::LIVE)
                        ->on('i.amount_minor', '=', 'c.amount_minor');
                })
                ->selectRaw("c.role, COALESCE(i.status, p.status, 'unmatched') as outcome, COUNT(*) as total")
                ->groupBy('c.role', 'i.status', 'p.status')->orderBy('c.role')->get();
            if ($rows->isEmpty()) $this->info('No registered live mobile collections.');
            foreach ($rows as $row) $this->line("$row->role $row->outcome $row->total");
            return 0;
        }
        $started = microtime(true);
        $checked = $finished = $errors = 0;
        $due = DB::table('staging_live_collections')->where('next_check_at', '<=', now())
            ->orderBy('next_check_at')->limit(50)->get();
        foreach ($due as $item) {
            if (microtime(true) - $started > 35) break;
            $query = DB::table('staging_live_collections')->where('reference', $item->reference);
            $age = now()->timestamp - strtotime($item->created_at);
            $minutes = match (true) {
                $age < 600 => 1,
                $age < 3600 => 5,
                $age < 86400 => 30,
                default => 360,
            };
            // Claim before network I/O. A crashed worker leaves a scheduled retry.
            $next = now()->addMinutes($minutes)->toDateTimeString();
            if (!(clone $query)->where('next_check_at', $item->next_check_at)->update(['next_check_at' => $next])) continue;
            $checked++;
            try {
                if ($this->terminal($item)) {
                    $query->where('next_check_at', $next)->update(['next_check_at' => null]);
                    $finished++;
                }
            } catch (\Throwable $e) {
                $errors++;
                Log::warning('Mobile collection check deferred', ['role' => $item->role, 'exception' => get_class($e)]);
            }
        }
        $this->info("Checked $checked, terminal $finished, errors $errors");
        return $errors ? 1 : 0;
    }

    private function terminal(object $item): bool
    {
        $gateway = StagingCollection::forReference($item->reference, $item->role);
        if (!$gateway || !$gateway->configured()) throw new \RuntimeException('Unavailable collection gateway');
        if (in_array($item->role, ['agent', 'driver'], true)) {
            return app(OperatorPurchaseVerifier::class)->live($item->reference, $gateway) !== 'pending';
        }
        if ($item->role !== 'customer') throw new \UnexpectedValueException('Unknown app');
        $intent = PortalPaymentIntent::where('intent_id', $item->reference)
            ->where('provider', 'lipila')->where('provider_environment', StagingCollection::LIVE)
            ->where('currency', 'ZMW')->where('method', 'mobile-money')->whereNull('initiated_by')
            ->where('amount_minor', $item->amount_minor)
            ->whereIn('client_id', DB::table('clients')->select('id')->where('user_id', $item->user_id))
            ->firstOrFail();
        $result = (new LipilaPayments($gateway))->refresh($intent);
        return in_array($result->status, ['succeeded', 'failed', 'review'], true);
    }
}
