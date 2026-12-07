<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Modules\CustomerPortalApi\Models\PortalPaymentIntent;
use Modules\CustomerPortalApi\Services\LipilaGateway;
use Modules\CustomerPortalApi\Services\LipilaPayments;
use Modules\Fcp\Services\FcpOnlinePayments;

class ReconcileLipilaPayments extends Command
{
    protected $signature = 'payments:reconcile-lipila {--supplier}';
    protected $description = 'Check pending Lipila payments without issuing new charges';

    public function handle(LipilaGateway $gateway, LipilaPayments $payments, FcpOnlinePayments $supplierPayments)
    {
        if (!$gateway->configured()) return 0;
        $started = microtime(true);
        if ($this->option('supplier')) {
            $attempts = DB::table('fcp_payment_attempts')->whereIn('status', FcpOnlinePayments::PENDING)
                ->orderBy('last_checked_at')->limit(50)->get();
            foreach ($attempts as $attempt) {
                if (microtime(true) - $started > 40) break;
                try {
                    $supplierPayments->refresh($attempt);
                } catch (\Throwable $e) {
                    Log::warning('Supplier payment reconciliation deferred.', ['reference' => $attempt->reference, 'exception' => get_class($e)]);
                }
            }
            return 0;
        }
        $intents = PortalPaymentIntent::where('provider', 'lipila')->whereIn('status', ['processing', 'requires_action'])
            ->orderBy('last_checked_at')->limit(50)->get();
        foreach ($intents as $intent) {
            if (microtime(true) - $started > 40) break;
            try { $payments->refresh($intent); }
            catch (\Throwable $e) { Log::warning('Lipila reconciliation deferred.', ['intent_id' => $intent->intent_id, 'exception' => get_class($e)]); }
        }
        return 0;
    }
}
