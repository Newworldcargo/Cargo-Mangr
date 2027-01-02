<?php

namespace Modules\CustomerPortalApi\Services\Pricing;

use InvalidArgumentException;
use Modules\CustomerPortalApi\Models\PortalQuote;

class MobileBookingQuoteSigner
{
    public function sign(array $payload): string
    {
        return hash_hmac('sha256', $this->encode($payload), $this->key());
    }

    public function requestHash(array $request): string
    {
        return hash('sha256', $this->encode($request));
    }

    public function requireValidQuote(array $pricing, int $clientId, string $service): PortalQuote
    {
        $payload = (array) ($pricing['quotePayload'] ?? []);
        $signature = (string) ($pricing['quoteSignature'] ?? '');

        if (($pricing['quoteSource'] ?? null) !== 'server' || $payload === [] || $signature === '') {
            throw new InvalidArgumentException('A signed server quote is required.');
        }
        if (!hash_equals($this->sign($payload), $signature)) {
            throw new InvalidArgumentException('The quote signature is invalid.');
        }
        if ((string) ($payload['customerId'] ?? '') !== (string) $clientId || (string) ($payload['service'] ?? '') !== $service) {
            throw new InvalidArgumentException('The quote does not belong to this booking.');
        }
        if ($this->requestHash((array) ($pricing['request'] ?? [])) !== (string) ($payload['requestHash'] ?? '')) {
            throw new InvalidArgumentException('The booking details changed after the quote was issued.');
        }

        $quote = PortalQuote::whereKey($payload['quoteId'] ?? null)
            ->where('client_id', $clientId)
            ->where('status', 'active')
            ->first();
        if (!$quote || !$quote->expires_at || $quote->expires_at->isPast()) {
            throw new InvalidArgumentException('The quote is unavailable or expired.');
        }
        if ((int) $quote->amount_minor !== (int) round(((float) ($payload['total'] ?? -1)) * 100)) {
            throw new InvalidArgumentException('The quote amount does not match the server record.');
        }
        if (strtoupper((string) $quote->currency) !== strtoupper((string) ($payload['currency'] ?? ''))) {
            throw new InvalidArgumentException('The quote currency does not match the server record.');
        }

        return $quote;
    }

    /** A signed pricing request cannot authorize a different dispatch form. */
    public function validateLocalDraft(PortalQuote $quote, array $payload, array $rows): void
    {
        $request = $quote->snapshot['request'] ?? [];
        $form = $payload['form'] ?? [];
        foreach (['pickup','destination'] as $point) {
            foreach (['latitude','longitude'] as $axis) {
                $actual = $form[$point.ucfirst($axis)] ?? null;
                $expected = $request[$point][$axis] ?? null;
                if (!is_numeric($actual) || !is_numeric($expected) || (float)$actual !== (float)$expected) {
                    throw new InvalidArgumentException('Booking coordinates changed.');
                }
            }
            if (isset($request[$point]['branchId']) && (string)$request[$point]['branchId'] !== (string)($form[$point.'BranchId'] ?? '')) {
                throw new InvalidArgumentException('Booking branch changed.');
            }
        }
        foreach (['schedule','scheduledAt','fulfilment'] as $field) {
            if (($form[$field] ?? null) !== ($request[$field] ?? null)) throw new InvalidArgumentException('Service details changed.');
        }
        $draft = $payload['draft'] ?? [];
        if (isset($draft['vehicle']) && $draft['vehicle'] !== ($request['vehicleType'] ?? 'scooter')
            || isset($draft['handling']) && ($draft['handling'] === 'fragile') !== (bool)$request['cargo']['fragile']) {
            throw new InvalidArgumentException('Service requirements changed.');
        }
        $items = $request['cargo']['items'] ?? [];
        if ($items) {
            if (count($items) !== count($rows)) throw new InvalidArgumentException('Cargo changed.');
            foreach ($rows as $i=>$row) {
                $item = $items[$i] ?? [];
                if ((int)($item['quantity'] ?? 1) !== $row['quantity'] || (float)($item['weight'] ?? 0) !== $row['weight']) {
                    throw new InvalidArgumentException('Cargo changed.');
                }
            }
        } elseif (array_sum(array_column($rows,'weight')) > (float)($request['cargo']['totalWeight'] ?? 0)+0.000001) {
            throw new InvalidArgumentException('Cargo weight changed.');
        }
    }

    /** Bind the versioned form and cargo rows to the server's priced snapshot for every paid service. */
    public function validateVersionedDraft(PortalQuote $quote, array $payload, array $rows): void
    {
        $request = $quote->snapshot['request'] ?? [];
        $form = $payload['form'] ?? [];
        foreach (['pickup','destination'] as $point) {
            foreach (['latitude','longitude'] as $axis) {
                $actual = $form[$point.ucfirst($axis)] ?? null;
                $expected = $request[$point][$axis] ?? null;
                if (($actual === null) !== ($expected === null) || ($actual !== null &&
                    (!is_numeric($actual) || !is_numeric($expected) || (float)$actual !== (float)$expected))) {
                    throw new InvalidArgumentException('Booking coordinates changed.');
                }
            }
            if (($form[$point.'BranchId'] ?? null) !== ($request[$point]['branchId'] ?? null)) {
                throw new InvalidArgumentException('Booking branch changed.');
            }
        }
        foreach (['schedule','scheduledAt','fulfilment','transportMode','vehicleType'] as $field) {
            if (($form[$field] ?? null) !== ($request[$field] ?? null)) throw new InvalidArgumentException('Service details changed.');
        }
        if ((($form['handling'] ?? 'standard') === 'fragile') !== (bool)($request['cargo']['fragile'] ?? false)) {
            throw new InvalidArgumentException('Handling changed.');
        }
        if (($request['service'] ?? '') === 'intercity' &&
            ($form['packageType'] ?? 'standard') !== ($request['cargo']['packageType'] ?? 'standard')) {
            throw new InvalidArgumentException('Packaging changed.');
        }
        $items = $request['cargo']['items'] ?? [];
        if (!is_array($items) || count($items) !== count($rows)) throw new InvalidArgumentException('Cargo changed.');
        $totalWeight = 0.0; $declaredValue = 0.0;
        foreach ($rows as $i=>$row) {
            $item = $items[$i] ?? [];
            if (($item['name'] ?? null) !== $row['name'] || (int)($item['quantity'] ?? 0) !== $row['quantity'] ||
                (float)($item['weight'] ?? 0) !== $row['weight'] || (float)($item['amount'] ?? 0) !== $row['amount']) {
                throw new InvalidArgumentException('Cargo changed.');
            }
            $totalWeight += $row['quantity'] * $row['weight'];
            $declaredValue += $row['quantity'] * $row['amount'];
        }
        if (abs($totalWeight - (float)($request['cargo']['totalWeight'] ?? 0)) > 0.000001 ||
            abs($declaredValue - (float)($request['cargo']['declaredValue'] ?? 0)) > 0.000001) {
            throw new InvalidArgumentException('Cargo totals changed.');
        }
    }

    private function encode(array $value): string
    {
        return json_encode($this->canonicalize($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function canonicalize(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalize($item);
            }
        }

        return $value;
    }

    private function key(): string
    {
        $key = (string) config('app.key');
        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7), true) ?: $key;
        }

        return $key;
    }
}
