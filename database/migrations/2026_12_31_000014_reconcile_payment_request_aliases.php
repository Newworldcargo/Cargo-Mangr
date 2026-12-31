<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('portal_payment_request_aliases')) return;

        DB::transaction(function () {
            $legacy = DB::table('portal_payment_request_aliases as a')
                ->leftJoin('customer_portal_payment_intents as p', function ($join) {
                    $join->on('p.id', '=', 'a.payment_intent_id')->on('p.client_id', '=', 'a.client_id');
                })
                ->leftJoin('customer_portal_payment_request_aliases as c', function ($join) {
                    $join->on('c.client_id', '=', 'a.client_id')->on('c.request_key', '=', 'a.request_key');
                });
            if ((clone $legacy)->whereNull('p.invoice_id')
                ->orWhereColumn('c.payment_intent_id', '<>', 'a.payment_intent_id')
                ->orWhereColumn('c.invoice_id', '<>', 'p.invoice_id')
                ->orWhereColumn('c.request_fingerprint', '<>', 'a.request_fingerprint')->exists()) {
                throw new RuntimeException('Payment request history requires reconciliation.');
            }
            DB::table('customer_portal_payment_request_aliases')->insertUsing(
                ['client_id','invoice_id','request_key','payment_intent_id','request_fingerprint','created_at','updated_at'],
                $legacy->whereNull('c.id')->select('a.client_id','p.invoice_id','a.request_key',
                    'a.payment_intent_id','a.request_fingerprint','a.created_at', DB::raw('a.created_at as updated_at'))
            );
        });
    }

    public function down(): void
    {
        // Never discard payment request bindings.
    }
};
