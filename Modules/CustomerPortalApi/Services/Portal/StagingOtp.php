<?php

namespace Modules\CustomerPortalApi\Services\Portal;

use App\Models\User;
use RuntimeException;

/** Staging-only mail transport. No global mail overrides, outbox or SMS. */
final class StagingOtp
{
    public static function customer(User $user): bool
    {
        return (int) $user->role === 4 && self::approved($user);
    }

    public static function approved(User $user): bool
    {
        if (!app()->environment('staging') || config('app.debug') ||
            rtrim((string) config('app.url'), '/') !== 'https://staging.newworldcargo.com' ||
            !in_array(config('mail.driver') ?? config('mail.default'), ['log', 'array'], true) ||
            !in_array((int) $user->role, [2, 4, 5, User::MOBILE_APPLICANT], true) || (int) $user->id <= 0) {
            return false;
        }
        $accounts = config('mobile_staging.otp_users', []);
        $expected = $accounts[$user->id] ?? null;
        return is_string($expected) && filter_var($expected, FILTER_VALIDATE_EMAIL) &&
            strcasecmp($expected, (string) $user->email) === 0;
    }

    public static function settings(): array
    {
        $s = config('mobile_staging.smtp', []);
        if (!app()->environment('staging') ||
            !filter_var($s['to'] ?? '', FILTER_VALIDATE_EMAIL) ||
            !filter_var($s['from'] ?? '', FILTER_VALIDATE_EMAIL) ||
            !filter_var($s['host'] ?? '', FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ||
            !in_array($s['port'] ?? 0, [465, 587], true) ||
            empty($s['username']) || empty($s['password'])) {
            throw new RuntimeException('Dedicated staging OTP SMTP settings are incomplete.');
        }
        return $s;
    }

    public static function deliver(User $user, string $code, string $purpose): void
    {
        if (!self::approved($user) || !preg_match('/^[0-9]{6}$/D', $code) ||
            !in_array($purpose, ['password reset', 'account verification', 'application verification'], true)) {
            throw new RuntimeException('Staging OTP recipient denied.');
        }
        $s = self::settings();
        $transport = new \Swift_SmtpTransport($s['host'], $s['port'], $s['port'] === 465 ? 'ssl' : 'tls');
        $transport->setUsername($s['username'])->setPassword($s['password'])->setTimeout(10);
        // Only this fixed QA mailbox receives codes. No request or user data sets the recipient.
        $message = (new \Swift_Message('NWC staging '.$purpose))
            ->setFrom([$s['from'] => 'NWC Staging'])->setTo([$s['to']])
            ->setBody("Your NWC staging {$purpose} code is {$code}.\nIt expires in 10 minutes. Do not share it.");
        if ((new \Swift_Mailer($transport))->send($message) !== 1) {
            throw new RuntimeException('Staging SMTP did not accept the message.');
        }
    }
}
