<?php

// Staging only: read schema, registered routes and non-secret safety flags.
// Does not run migrations, access account data, send messages or call a payment provider.
if (PHP_SAPI !== 'cli') exit(2);
if ($argc !== 2 || !preg_match('/^[a-f0-9]{40}$/D', $argv[1])) {
    fwrite(STDERR, "Supply the independently verified full backend candidate SHA.\n");
    exit(2);
}

try {
    require __DIR__.'/../vendor/autoload.php';
    $app = require __DIR__.'/../bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    if (!$app->environment('staging') || rtrim((string) config('app.url'), '/') !== 'https://staging.newworldcargo.com') {
        fwrite(STDERR, "Refusing non-NWC-staging environment.\n");
        exit(2);
    }
    $migrator = $app->make('migrator');
    $paths = array_merge([$app->databasePath('migrations')], $migrator->paths());
    $pending = array_values(array_diff(array_keys($migrator->getMigrationFiles($paths)), $migrator->getRepository()->getRan()));
    sort($pending);
    $schema = [
        'staging_mobile_grants'=>['device_hash','user_id','role','access_version'],
        'customer_portal_payment_request_aliases'=>['invoice_id','request_key'],
        'mobile_assignments'=>['shipment_id','active_shipment','revision','state'],
        'mobile_dispatch_events'=>['receipt','revision','expected_pieces','counted_pieces','evidence_note'],
        'mobile_delivery_incidents'=>['open_assignment','status'],
        'mobile_branch_counts'=>['state','expected','counted'],
        'operator_settlement_cases'=>['entry_id','open_entry','status','grant_id','author','reviewer'],
        'operator_entries'=>['user_id','role','kind','amount_minor','reference'],
    ];
    $missingSchema = [];
    foreach ($schema as $table => $columns) {
        if (!Illuminate\Support\Facades\Schema::hasTable($table)) {
            $missingSchema[] = $table;
            continue;
        }
        foreach ($columns as $column) {
            if (!Illuminate\Support\Facades\Schema::hasColumn($table, $column)) $missingSchema[] = $table.'.'.$column;
        }
    }
    $expected = [
        'GET api/v1/mobile/customer/dashboard',
        'GET api/v1/mobile/customer/assignments/{assignment}/confirmation',
        'POST api/v1/mobile/customer/assignments/{assignment}/confirm',
        'GET api/v1/mobile/{role}/assignments',
        'GET api/v1/mobile/{role}/activity',
        'POST api/v1/mobile/{role}/assignments/{assignment}/actions',
        'POST api/v1/mobile/{role}/assignments/{assignment}/incidents',
        'GET api/v1/mobile/{role}/wallet',
        'GET api/v1/payments/invoices/{invoice}/requests/{requestKey}',
        'GET api/v1/returns',
        'POST api/v1/returns',
    ];
    $registered = [];
    foreach ($app['router']->getRoutes()->getRoutes() as $route) {
        foreach ($route->methods() as $method) $registered[$method.' '.$route->uri()] = true;
    }
    $missingRoutes = array_values(array_filter($expected, fn ($route) => !isset($registered[$route])));
    $report = [
        'schemaVersion'=>1, 'environment'=>'staging', 'candidate'=>$argv[1], 'checkedAt'=>gmdate('c'),
        'pendingMigrations'=>$pending,'missingSchema'=>$missingSchema,'missingRoutes'=>$missingRoutes,
        'debugEnabled'=>(bool) config('app.debug'),
        'liveCollectionsEnabled'=>(bool) config('lipila.staging_live.enabled'),
        'providerCollectionsEnabled'=>(bool) config('lipila.enabled'),
        'pieceChecksEnabled'=>(bool) config('mobile_operations.piece_checks'),
        'matchingEnabled'=>(bool) config('nwc_matching.enabled'),
    ];
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
    // Actual source identity must separately pass check-release-drift.py.
    // Payment/UAT runs need Finance's isolated provider evidence, not this flag check alone.
    exit($pending || $missingSchema || $missingRoutes || $report['debugEnabled'] ||
        $report['liveCollectionsEnabled'] || $report['providerCollectionsEnabled'] ? 1 : 0);
} catch (Throwable $error) {
    // Do not emit connection strings, SQL, account data, secrets or stack traces.
    fwrite(STDERR, 'Attestation unavailable: '.get_class($error).PHP_EOL);
    exit(2);
}
