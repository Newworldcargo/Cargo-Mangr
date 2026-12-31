<?php

namespace Modules\CustomerPortalApi\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Deliberately never registered as the application's default payment gateway.
final class StagingCollection extends LipilaGateway
{
    public const LIVE = 'https://blz.lipila.io';

    private function __construct(private string $role, private int $user) {}

    protected function setting(string $key)
    {
        return match ($key) {
            'base_url' => self::LIVE,
            'callback_url' => 'https://staging.newworldcargo.com/api/v1/payments/lipila/webhook',
            default => config('lipila.staging_live.'.$key),
        };
    }

    public static function active(): bool
    {
        return app()->environment('staging')
            && config('lipila.callback_url') === 'https://staging.newworldcargo.com/api/v1/payments/lipila/webhook' && !config('app.debug')
            && config('app.url') === 'https://staging.newworldcargo.com'
            && !config('lipila.enabled') && config('lipila.base_url') === 'https://api.lipila.dev'
            && !config('lipila.secret_key') && !config('lipila.webhook_secret')
            && config('customerportalapi.payment_provider') === 'lipila'
            && config('lipila.staging_live.secret_key') && config('lipila.staging_live.webhook_secret');
    }

    public static function forUser(string $role, int $user): ?self
    {
        if (!self::active() || $user <= 0 || !in_array($role, ['customer', 'agent', 'driver'], true)) {
            return null;
        }
        return new self($role, $user);
    }

    public static function forReference(string $reference, string $role): ?self
    {
        if (!self::active() || !Str::isUuid($reference)) return null;
        $row = DB::table('staging_live_collections')->where(compact('reference', 'role'))->first();
        return $row ? new self($role, (int) $row->user_id) : null;
    }

    public function ready(): bool
    {
        return self::active() && config('lipila.staging_live.enabled') === true && $this->configured();
    }

    // Only references created here may reach the live API, including during reconciliation.
    public function reserve(string $reference, int $minor): void
    {
        abort_unless(DB::transactionLevel() && $minor > 0 && $this->ready(), 503);
        DB::table('staging_live_collections')->insert([
            'reference' => $reference, 'role' => $this->role, 'user_id' => $this->user,
            'amount_minor' => $minor, 'created_at' => now(), 'next_check_at' => now()->addMinute(),
        ]);
    }

    public function collect(array $payload, ?array $customer = null): array
    {
        abort_unless($customer === null && $payload['currency'] === 'ZMW'
            && preg_match('/^260[79][0-9]{8}$/D', $payload['accountNumber'])
            && DB::table('staging_live_collections')->where([
                'reference' => $payload['referenceId'],
                'role' => $this->role, 'user_id' => $this->user,
                'amount_minor' => PaymentAttemptGuard::minorUnits($payload['amount']),
            ])->exists(), 403);
        return parent::collect($payload);
    }

    public function status(string $reference): ?array
    {
        abort_unless(self::forReference($reference, $this->role)?->user === $this->user, 403);
        return parent::status($reference);
    }
}
