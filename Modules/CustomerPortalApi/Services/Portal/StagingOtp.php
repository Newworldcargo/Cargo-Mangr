<?php

namespace Modules\CustomerPortalApi\Services\Portal;

use App\Models\User;
use Modules\CustomerPortalApi\Models\StagingCustomerCredential;
use RuntimeException;

/** Staging-only mail transport. No global mail overrides, outbox or SMS. */
final class StagingOtp
{
    public static function customer(User|StagingCustomerCredential $user): bool
    {
        return self::approved($user) && ($user instanceof StagingCustomerCredential
            || (int) $user->role === 4
            || (in_array((int) $user->role, [2, 5], true) && app(PortalCustomerAccess::class)->canAccess($user)));
    }

    public static function approved(User|StagingCustomerCredential $user): bool
    {
        if (!app()->environment('staging') || config('app.debug') ||
            rtrim((string) config('app.url'), '/') !== 'https://staging.newworldcargo.com' ||
            !in_array(config('mail.driver') ?? config('mail.default'), ['log', 'array'], true) ||
            (int) $user->id <= 0) {
            return false;
        }
        if ($user instanceof StagingCustomerCredential) {
            return $user->current() && filter_var($user->email, FILTER_VALIDATE_EMAIL);
        }
        if (!in_array((int) $user->role, [2, 4, 5, User::MOBILE_APPLICANT], true)) {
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
            !filter_var($s['from'] ?? '', FILTER_VALIDATE_EMAIL) ||
            !filter_var($s['host'] ?? '', FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ||
            !in_array($s['port'] ?? 0, [465, 587], true) ||
            empty($s['username']) || empty($s['password'])) {
            throw new RuntimeException('Dedicated staging OTP SMTP settings are incomplete.');
        }
        return $s;
    }

    public static function message(User|StagingCustomerCredential $user, string $code, string $purpose): \Swift_Message
    {
        if (($user instanceof StagingCustomerCredential && $purpose !== 'password reset')
            || !self::approved($user) || !preg_match('/^[0-9]{6}$/D', $code) ||
            !in_array($purpose, ['password reset', 'account verification', 'application verification'], true)) {
            throw new RuntimeException('Staging OTP recipient denied.');
        }
        // approved() binds the database user ID to this exact account email.
        $from = self::settings()['from'];
        return (new \Swift_Message('New World Cargo '.$purpose.' code'))
            ->setFrom([$from => 'New World Cargo'])
            ->setTo([$user->email])
            ->setBody("Your New World Cargo {$purpose} code is {$code}.\n\nIt expires in 10 minutes. Do not share it with anyone.\n\nIf you didn't request this code, you can ignore this email.");
    }

    public static function deliver(User|StagingCustomerCredential $user, string $code, string $purpose): void
    {
        $message = self::message($user, $code, $purpose);
        $s = self::settings();
        $transport = new \Swift_SmtpTransport($s['host'], $s['port'], $s['port'] === 465 ? 'ssl' : 'tls');
        $transport->setUsername($s['username'])->setPassword($s['password'])->setTimeout(10);
        if ((new \Swift_Mailer($transport))->send($message) !== 1) {
            throw new RuntimeException('Staging SMTP did not accept the message.');
        }
        \Illuminate\Support\Facades\Log::info('OTP accepted by SMTP', ['purpose' => $purpose]);
    }
}
