"""Read-only local staging checks. Never print provider settings or customer data."""
import json
from pathlib import Path
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[1]
STAGE = Path('/srv/nwc-staging/app')
SCOPE = [
    'database/migrations/2026_12_31_000010_mobile_match_requests.php','app/Jobs/MatchLocalShipment.php',
    'config/nwc_routes.php', 'Modules/Cargo/Services/OnlineBookingService.php',
    'config/nwc_matching.php', 'app/Console/Commands/MatchingRound.php',
    'Modules/Cargo/Resources/views/adminLte/pages/dispatch', 'config/mobile_operations.php',
    'database/migrations/2026_12_31_000004_mobile_delivery_incidents.php',
    'database/migrations/2026_12_31_000005_mobile_activity_reads.php',
    'database/migrations/2026_12_31_000006_mobile_conversations.php',
    'database/migrations/2026_12_31_000007_mobile_message_reads.php',
    'database/migrations/2026_12_31_000008_mobile_incident_ownership.php',
    'database/migrations/2026_12_31_000009_mobile_branch_counts.php',
    'Modules/Cargo/Services/Mobile', 'Modules/Cargo/Http/Controllers/DispatchController.php',
    'Modules/Cargo/Services/ShipmentDispatchService.php', 'Modules/CustomerPortalApi',
    'app/Http/Controllers/Api/MobileOperationsController.php',
    'app/Http/Controllers/Api/OperatorWalletController.php', 'routes/mobile-operations.php',
    'config/lipila.php', 'app/Console/Commands/ReconcileMobileCollections.php',
]

# Use effective Laravel configuration, including cached settings. No provider requests.
PROBE = r"""
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('staging') ||
    config('database.connections.'.config('database.default').'.database') !== 'nwc_stage_full_20261229') {
    exit(2);
}
$gateway = app(Modules\CustomerPortalApi\Services\LipilaGateway::class);
$routes = app('router')->getRoutes();
$checks = [
    'staging migrations applied' => count(array_diff(
        array_keys($app['migrator']->getMigrationFiles(array_merge($app['migrator']->paths(), [database_path('migrations')]))),
        $app['migrator']->getRepository()->getRan()
    )) === 0,
    'customer and operator routes' => true,
    'default API host isolated' => config('lipila.base_url') === 'https://api.lipila.dev',
    'staging webhook URL' => config('lipila.callback_url') === 'https://staging.newworldcargo.com/api/v1/payments/lipila/webhook',
    'customer provider selected' => config('customerportalapi.payment_provider') === 'lipila',
    'mobile collections enabled' => $gateway->ready(),
    'mobile provider configuration present' => $gateway->configured(),
];
if ($live = Modules\CustomerPortalApi\Services\StagingCollection::forUser('customer', 1)) {
    $checks['live mobile configuration isolated'] = !$gateway->configured();
    $checks['mobile collections enabled'] = $live->ready();
    $checks['mobile provider configuration present'] = $live->configured();
}
foreach ([
    ['GET', 'mobile/customer/dashboard', 'customerDashboard'],
    ['GET', 'mobile/customer/conversations', 'conversations'],
    ['POST', 'mobile/customer/conversations/1/read', 'conversations'],
    ['GET', 'mobile/agent/conversations/1', 'conversations'],
    ['POST', 'mobile/driver/conversations/1', 'conversations'],
    ['GET', 'mobile/customer/assignments/1/confirmation', 'confirmation'],
    ['POST', 'mobile/customer/assignments/1/confirm', 'confirm'],
    ['GET', 'mobile/agent/wallet', 'show'],
    ['GET', 'mobile/driver/matching/capability', 'matchingCapability'],
    ['GET', 'mobile/agent/matching/capability', 'matchingCapability'],
    ['POST', 'mobile/driver/matching/consent/start', 'matchingConsent'],
    ['POST', 'mobile/agent/matching/consent/end', 'matchingConsent'],
    ['POST', 'mobile/driver/matching/check-in', 'matchingCheckIn'],
    ['POST', 'mobile/agent/matching/check-in', 'matchingCheckIn'],
    ['POST', 'mobile/agent/activity/read', 'acknowledge'],
    ['POST', 'mobile/driver/activity/read', 'acknowledge'],
    ['GET', 'shipments/1/proof-of-delivery-document', 'proofOfDeliveryDocument'],
    ['POST', 'notifications/read-all', 'readAll'],
    ['POST', 'mobile/driver/assignments/1/actions', 'act'],
    ['POST', 'mobile/driver/assignments/1/incidents', 'incident'],
    ['POST', 'mobile/agent/assignments/1/incidents', 'incident'],
    ['GET', 'payments/invoices/1/checkout', 'checkout'],
    ['GET', 'payments/invoices/1/requests/123e4567-e89b-42d3-a456-426614174000', 'requestIntent'],
    ['POST', 'payments/lipila/webhook', Modules\CustomerPortalApi\Http\Controllers\Api\V1\LipilaWebhookController::class],
] as [$verb, $uri, $action]) {
    $request = Illuminate\Http\Request::create('https://staging.newworldcargo.com/api/v1/'.$uri, $verb);
    try {
        $route = $routes->match($request);
        if ($route->getActionMethod() !== $action) $checks['customer and operator routes'] = false;
    } catch (Throwable $e) {
        $checks['customer and operator routes'] = false;
    }
}
echo json_encode($checks, JSON_THROW_ON_ERROR);
"""


def git(*args):
    return subprocess.check_output(['git', *args], cwd=ROOT, stderr=subprocess.DEVNULL).decode().strip()


def main():
    revision = git('rev-parse', 'HEAD')
    files = {}
    for entry in git('ls-tree', '-r', revision, '--', *SCOPE).splitlines():
        info, name = entry.split('\t', 1)
        files[name] = info.split()[2]
    if not files or not STAGE.is_dir():
        raise ValueError
    changed = [name for name in files if not (STAGE / name).is_file()
               or git('hash-object', '--no-filters', str(STAGE / name)) != files[name]]
    print(f'Checked {len(files)} tracked mobile files against {revision}')
    if changed:
        for name in changed:
            print('STOP deployment mismatch', name)
        return 2
    print('PASS scoped file comparison')
    output = subprocess.run(['php8.3', '-r', PROBE], cwd=STAGE, capture_output=True,
                            timeout=30, check=True).stdout
    checks = json.loads(output)
    if not isinstance(checks, dict) or not checks:
        raise ValueError
    for name, passed in checks.items():
        print('PASS' if passed is True else 'STOP', name)
    return 0 if all(value is True for value in checks.values()) else 1


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (OSError, ValueError, subprocess.SubprocessError):
        sys.exit('STOP could not verify staging environment, repository or runtime')
