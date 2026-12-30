<?php

// Run as the staging deploy user from the Laravel root.
// Use python3 scripts/staging-auth.py --sessions for a hidden password prompt.
// Or use --migrations-only. No migrations are executed.
// JSON format: {"agent":{"email":"...","password":"..."},"driver":{"email":"...","password":"..."}}

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

function smokeCheck(bool $condition, string $label): bool
{
    echo ($condition ? 'PASS ' : 'FAIL ').$label.PHP_EOL;
    return $condition;
}

function smokeRequest(string $role, string $action, string $token = '', array $body = [])
{
    $url = 'https://staging.newworldcargo.com/api/v1/mobile/'.$role.'/auth/'.$action;
    $client = Http::acceptJson()->withHeaders([
        'X-NWC-Mobile-Client' => '1', 'Cache-Control' => 'no-store',
    ])->withOptions(['allow_redirects' => false, 'verify' => true, 'connect_timeout' => 5,
        'curl' => [CURLOPT_RESOLVE => ['staging.newworldcargo.com:443:127.0.0.1'], CURLOPT_PROXY => '']])->timeout(15);
    if ($token !== '') {
        $client->withToken($token);
    }
    return $action === 'me' ? $client->get($url) : $client->post($url, $body);
}

function smokeRole(string $role, array $account): bool
{
    $email = $account['email'] ?? null;
    $password = $account['password'] ?? null;
    if (!is_string($email) || !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        !is_string($password) || $password === '') {
        return smokeCheck(false, "$role needs email and password in the private input stream");
    }
    $user = \App\Models\User::where('email', $email)->first();
    if (app(\Modules\Users\Services\MobileAccess::class)->version($user, $role) === null) {
        return smokeCheck(false, "$role account missing, unverified or not granted access");
    }
    $id = $user->id;
    $login = smokeRequest($role, 'login', '', compact('email', 'password'));
    $token = $login->json('data.access_token');
    if ($login->status() !== 200 || !is_string($token) || !preg_match('/^[a-zA-Z0-9]{64}$/D', $token)) {
        return smokeCheck(false, "$role login or token format HTTP ".$login->status());
    }
    $ok = false;
    try {
        $ok = smokeCheck($login->json('data.role') === $role &&
            $login->json('data.token_type') === 'Bearer' && $login->json('data.remembered') === true &&
            $login->json('data.expires_in') === null,
            "$role login and persistent device session");
        $grant = StagingDeviceGrant::lookup($role, $token);
        $ok = smokeCheck($grant && (string) $grant->user_id === (string) $id,
            "$role durable device grant") && $ok;
        foreach (['identity', 'session persistence'] as $step) {
            if ($step === 'session persistence') {
                sleep(1);
            }
            $me = smokeRequest($role, 'me', $token);
            $ok = smokeCheck($me->status() === 200 && $me->json('data.role') === $role &&
                (string) $me->json('data.user_id') === (string) $id,
                "$role $step HTTP ".$me->status()) && $ok;
        }
        $other = $role === 'agent' ? 'driver' : 'agent';
        $cross = smokeRequest($other, 'me', $token);
        $ok = smokeCheck($cross->status() === 401 && $cross->json('message') === 'Unauthenticated.',
            "$role token rejected by $other HTTP ".$cross->status()) && $ok;
    } finally {
        try {
            $logout = smokeRequest($role, 'logout', $token);
            $ok = smokeCheck(!StagingDeviceGrant::lookup($role, $token), "$role device grant removed") && $ok;
            $ok = smokeCheck($logout->status() === 204, "$role logout HTTP ".$logout->status()) && $ok;
            $after = smokeRequest($role, 'me', $token);
            $ok = smokeCheck($after->status() === 401 && $after->json('message') === 'Unauthenticated.',
                "$role token revoked HTTP ".$after->status()) && $ok;
        } catch (Throwable $error) {
            $ok = smokeCheck(false, "$role logout or revocation unconfirmed");
        }
    }
    return $ok;
}

try {
    require __DIR__.'/../vendor/autoload.php';
    $app = require __DIR__.'/../bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    if (!$app->environment('staging')) {
        smokeCheck(false, 'Expected APP_ENV=staging');
        exit(2);
    }
} catch (Throwable $error) {
    fwrite(STDERR, "FAIL Laravel bootstrap. Check the staging release and dependencies.\n");
    exit(2);
}

$ok = false;
try {
    $migrator = $app->make('migrator');
    $paths = array_merge([$app->databasePath('migrations')], $migrator->paths());
    $files = $migrator->getMigrationFiles($paths);
    $pending = array_diff(array_keys($files), $migrator->getRepository()->getRan());
    $ok = smokeCheck(count($files) > 0 && !$pending, 'Registered migrations '.count($files).', pending '.count($pending));
    foreach ($pending as $name) {
        echo 'PENDING '.$name.PHP_EOL;
    }
} catch (Throwable $error) {
    smokeCheck(false, 'Migration status unknown. Check staging DB access and migration table.');
}
if (($argv[1] ?? '') === '--migrations-only') {
    exit($ok ? 0 : 1);
}
try {
    $roles = array_slice($argv, 2) ?: ['agent', 'driver'];
    if (!$ok || ($argv[1] ?? '') !== '--stdin' || array_diff($roles, ['agent', 'driver'])) {
        throw new RuntimeException();
    }
    $raw = stream_get_contents(STDIN, 65537);
    $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($data) || strlen($raw) > 65536) {
        throw new RuntimeException();
    }
} catch (Throwable $error) {
    fwrite(STDERR, "FAIL Use --stdin with private JSON and optional agent or driver argument.\n");
    exit(2);
}
foreach (array_unique($roles) as $role) {
    try {
        $account = $data[$role] ?? $data['accounts'][$role] ?? [
            'email' => $data[$role.'_email'] ?? null, 'password' => $data[$role.'_password'] ?? null,
        ];
        $ok = smokeRole($role, is_array($account) ? $account : []) && $ok;
    } catch (Throwable $error) {
        $ok = smokeCheck(false, "$role request or database error. Check staging logs.");
    }
}
exit($ok ? 0 : 1);
