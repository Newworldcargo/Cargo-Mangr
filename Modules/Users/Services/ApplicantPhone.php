<?php

namespace Modules\Users\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

final class ApplicantPhone
{
    public const RULE = 'regex:/^\+(?:260[679][0-9]{8}|(?!260)[1-9][0-9]{7,14})$/D';

    public static function validateOwner(array $details, string $prefix = ''): void
    {
        $country = ltrim($details['country_code'], '+');
        $local = $details['responsible_mobile'];
        if (!preg_match('/^\+?[1-9][0-9]{0,2}$/D', $details['country_code'])
            || !preg_match('/^[0-9]{5,14}$/D', $local)
            || !preg_match('/^[1-9][0-9]{7,14}$/D', $country.$local)
            || ($country === '260' && !preg_match('/^[679][0-9]{8}$/D', $local))) {
            throw ValidationException::withMessages([$prefix.'responsible_mobile' => 'Enter a country calling code and national mobile number without spaces or a trunk prefix.']);
        }
    }

    private static function key(string $session, string $phone): string
    {
        return 'applicant-proof:'.hash_hmac('sha256', $phone, $session);
    }

    public static function verifiedAt(string $session, string $phone): ?string
    {
        return Cache::get(self::key($session, $phone).':verified');
    }

    public static function available(int $id): bool
    {
        $config = config('mobile_staging.verify');
        return app()->environment('staging', 'testing') && !config('app.debug')
            && !empty($config['recipients'][$id])
            && !empty($config['account']) && !empty($config['token'])
            && preg_match('/^VA[a-f0-9]{32}$/iD', (string) $config['service']);
    }

    public function challenge(int $id, string $session, string $phone, ?string $code): void
    {
        $config = config('mobile_staging.verify');
        abort_unless(self::available($id) && $config['recipients'][$id] === $phone, 503, 'Phone verification unavailable.');

        $key = self::key($session, $phone);
        if ($code === null) {
            abort_unless(Cache::add('applicant-sms:'.$id, true, 60), 429);
            $action = 'Verifications';
            $fields = ['To' => $phone, 'Channel' => 'sms'];
        } else {
            $sid = Cache::get($key);
            abort_unless($sid, 422, 'Start phone verification again.');
            $action = 'VerificationCheck';
            $fields = ['VerificationSid' => $sid, 'Code' => $code];
        }

        try {
            $response = Http::asForm()->withBasicAuth($config['account'], $config['token'])
                ->withoutRedirecting()->timeout(8)->post('https://verify.twilio.com/v2/Services/'.$config['service'].'/'.$action, $fields);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            abort(503, 'Phone verification unavailable.');
        }
        if ($code === null) {
            abort_unless($response->successful() && $response->json('status') === 'pending'
                && $response->json('to') === $phone && is_string($response->json('sid')), 503);
            abort_unless(Cache::put($key, $response->json('sid'), 600), 503);
            return;
        }
        abort_unless($response->successful() && $response->json('status') === 'approved'
            && $response->json('to') === $phone && $response->json('sid') === $sid, 422, 'Invalid or expired verification.');
        Cache::forget($key);
        abort_unless(Cache::put($key.':verified', now()->toDateTimeString(), 1800), 503);
    }
}
