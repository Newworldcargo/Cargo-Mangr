<?php

namespace Modules\Fcp\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\CustomerPortalApi\Services\LipilaGateway;
use Modules\CustomerPortalApi\Services\PaymentAttemptGuard;

final class FcpOnlinePayments
{
    public const METHODS = ['mobile_money' => 'mobile-money', 'card' => 'card'];
    public const PENDING = ['processing', 'requires_action'];

    public function __construct(private LipilaGateway $gateway, private FcpFunding $funding) {}

    public function methods(object $request, ?array $quote): array
    {
        if (!$quote || $request->funded_transaction_id || !$this->gateway->ready()) return [];
        $method = self::METHODS[$request->payment_method] ?? null;
        if ($method === 'mobile-money' && $quote['currency'] === 'ZMW') return [$method];
        if ($method === 'card' && in_array($quote['currency'], ['USD', 'ZMW'], true)) return [$method];
        return [];
    }

    public function latest(int $requestId): ?object
    {
        return DB::table('fcp_payment_attempts')->where('customer_request_id', $requestId)
            ->orderByRaw("CASE WHEN status = 'review' THEN 0 ELSE 1 END")->orderByDesc('id')->first();
    }

    public function quote(object $request, ?object $attempt): ?array
    {
        return $attempt && in_array($attempt->status, [...self::PENDING, 'review', 'succeeded'], true)
            ? $this->savedQuote($attempt)
            : $this->funding->quote($request);
    }

    public function present(?object $attempt): ?array
    {
        if (!$attempt) return null;
        $quote = $this->savedQuote($attempt);
        return [
            'id' => $attempt->reference,
            'status' => $attempt->status,
            'revision' => 1,
            'method' => $attempt->method,
            'checkoutUrl' => $attempt->status === 'requires_action' ? $this->gateway->checkoutUrl($attempt->checkout_url) : null,
            'amount' => ['amountMinor' => PaymentAttemptGuard::minorUnits($quote['total_funds']), 'currency' => $quote['currency']],
        ];
    }

    public function start(object $request, array $input, ?int $initiatedBy = null): object
    {
        $newAttempt = false;
        $attempt = DB::transaction(function () use ($request, $input, $initiatedBy, &$newAttempt) {
            $locked = DB::table('fcp_customer_requests')->where('id', $request->id)->where('client_id', $request->client_id)
                ->lockForUpdate()->first();
            abort_unless($locked, 404);
            abort_if($initiatedBy !== null && $locked->branch_id !== $request->branch_id, 409);
            $attempts = DB::table('fcp_payment_attempts')->where('customer_request_id', $locked->id);
            $fingerprint = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
            $replay = (clone $attempts)->where('request_key', $input['idempotencyKey'])->first();
            if ($replay) {
                if (!hash_equals($replay->fingerprint, $fingerprint)) {
                    throw ValidationException::withMessages(['payment' => 'This payment attempt already used different details. Check its status.']);
                }
                return $replay;
            }

            $active = (clone $attempts)->whereIn('status', [...self::PENDING, 'review', 'succeeded'])->latest('id')->first();
            if ($active) return $active;
            $quote = $this->funding->quote($locked);
            if (!in_array($input['method'], $this->methods($locked, $quote), true)) {
                throw ValidationException::withMessages(['method' => 'This payment method is unavailable for the quoted currency.']);
            }
            if (!hash_equals($this->funding->token($locked, $quote), $input['quoteToken'])) {
                throw ValidationException::withMessages(['quoteToken' => 'The quote changed. Review the updated total before paying.']);
            }

            if (PaymentAttemptGuard::minorUnits($quote['total_funds']) === null) {
                throw ValidationException::withMessages(['payment' => 'Contact your branch to arrange payment for this amount.']);
            }

            $values = [
                'customer_request_id' => $locked->id,
                'reference' => (string) Str::uuid(),
                'request_key' => $input['idempotencyKey'],
                'fingerprint' => $fingerprint,
                'quote' => json_encode($quote, JSON_THROW_ON_ERROR),
                'method' => $input['method'],
                'environment' => config('lipila.base_url'),
                'status' => 'processing',
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if ($initiatedBy !== null) $values['initiated_by'] = $initiatedBy;
            $id = DB::table('fcp_payment_attempts')->insertGetId($values);
            $newAttempt = true;
            return DB::table('fcp_payment_attempts')->find($id);
        }, 3);

        if (!$newAttempt) return $attempt;
        $quote = $this->savedQuote($attempt);
        $card = $attempt->method === 'card';
        $payload = [
            'referenceId' => $attempt->reference,
            'amount' => PaymentAttemptGuard::minorUnits($quote['total_funds']) / 100,
            'currency' => $quote['currency'],
            'accountNumber' => $input['phone'],
            'narration' => 'New World Cargo supplier payment FCP-R-'.$request->id,
        ];
        if ($card) $payload['backUrl'] = 'https://app.newworldcargo.com/payments/suppliers/FCP-R-'.$request->id;

        try {
            $result = $this->gateway->collect($payload, $card ? $input['billing'] + ['phoneNumber' => $input['phone']] : null);
            $data = $result['data'];
            if ($result['accepted'] && ($data['referenceId'] ?? null) === $attempt->reference) {
                $url = $card ? $this->gateway->checkoutUrl($data['cardRedirectionUrl'] ?? null) : null;
                DB::table('fcp_payment_attempts')->where('id', $attempt->id)->where('status', 'processing')->update([
                    'checkout_url' => $url,
                    'status' => $url ? 'requires_action' : 'processing',
                    'provider_reference' => $this->providerReference($data),
                    'updated_at' => now(),
                ]);
            }
        } catch (\Throwable $exception) {
            Log::warning('Supplier collection needs status reconciliation.', ['reference' => $attempt->reference, 'error' => get_class($exception)]);
        }
        return DB::table('fcp_payment_attempts')->find($attempt->id);
    }

    public function refresh(object $attempt, bool $notification = false): object
    {
        if (in_array($attempt->status, ['succeeded', 'review'], true) || (!$notification && $attempt->status === 'failed')) return $attempt;
        if ($attempt->environment !== config('lipila.base_url')) {
            if ($notification) throw new \RuntimeException('Supplier payment belongs to another provider environment.');
            return $attempt;
        }
        $lock = Cache::lock('fcp-payment-status-'.$attempt->reference, 30);
        if (!$lock->get()) return DB::table('fcp_payment_attempts')->find($attempt->id);
        try {
            $attempt = DB::table('fcp_payment_attempts')->find($attempt->id);
            if (in_array($attempt->status, ['succeeded', 'review'], true) || (!$notification && $attempt->status === 'failed')) return $attempt;
            if (!$notification && $attempt->last_checked_at && strtotime($attempt->last_checked_at) > time() - 5) return $attempt;
            DB::table('fcp_payment_attempts')->where('id', $attempt->id)->update(['last_checked_at' => now()]);
            $data = $this->gateway->status($attempt->reference);
            if (($data['referenceId'] ?? null) !== $attempt->reference || ($data['type'] ?? null) !== 'Collection'
                || !in_array($data['status'] ?? null, ['Successful', 'Failed'], true)) {
                if ($notification) throw new \RuntimeException('Final supplier payment status is not available.');
                return $attempt;
            }
            $this->settle($attempt, $data);
            return DB::table('fcp_payment_attempts')->find($attempt->id);
        } finally {
            $lock->release();
        }
    }

    private function settle(object $attempt, array $data): void
    {
        DB::transaction(function () use ($attempt, $data) {
            $request = DB::table('fcp_customer_requests')->where('id', $attempt->customer_request_id)->lockForUpdate()->first();
            $locked = DB::table('fcp_payment_attempts')->where('id', $attempt->id)->lockForUpdate()->first();
            if (in_array($locked->status, ['succeeded', 'review'], true)) return;
            $quote = $this->savedQuote($locked);
            $amount = $data['amount'] ?? null;
            if (is_string($amount) && str_contains($amount, '.')) $amount = rtrim(rtrim($amount, '0'), '.');
            $success = $data['status'] === 'Successful';
            $reference = $this->providerReference($data) ?: $locked->provider_reference ?: $locked->reference;
            $actor = $locked->initiated_by ?? ($request ? DB::table('clients')->where('id', $request->client_id)->value('user_id') : null);
            if (($data['currency'] ?? null) !== $quote['currency']
                || PaymentAttemptGuard::minorUnits($amount) !== PaymentAttemptGuard::minorUnits($quote['total_funds'])
                || ($success && (!$actor || !$request || $request->funded_transaction_id || $locked->status === 'failed'))) {
                $status = 'review';
                Log::error('Supplier payment requires financial review.', ['reference' => $locked->reference]);
            } elseif ($success) {
                $this->funding->record($request, $quote, (int) $actor, $reference);
                $status = 'succeeded';
            } else {
                $status = 'failed';
            }
            DB::table('fcp_payment_attempts')->where('id', $locked->id)->update([
                'status' => $status,
                'provider_reference' => $reference,
                'checkout_url' => null,
                'updated_at' => now(),
            ]);
        }, 3);
    }

    private function savedQuote(object $attempt): array
    {
        return json_decode($attempt->quote, true, 512, JSON_THROW_ON_ERROR);
    }

    private function providerReference(array $data): ?string
    {
        return is_string($data['identifier'] ?? null) ? substr($data['identifier'], 0, 255) : null;
    }
}
