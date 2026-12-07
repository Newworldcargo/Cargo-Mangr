<?php

return [
    'enabled' => (bool) env('ZRA_ENABLED', false),
    'capture_enabled' => (bool) env('ZRA_CAPTURE_ENABLED', false),
    'submissions_enabled' => (bool) env('ZRA_SUBMISSIONS_ENABLED', false),
    'environment' => env('ZRA_ENVIRONMENT', 'sandbox'),
    'sandbox_branch_name' => env('ZRA_SANDBOX_BRANCH_NAME', 'Lusaka (Head Office) Branch'),
    'base_url' => env('ZRA_BASE_URL', ''),
    'allow_loopback_http' => (bool) env('ZRA_ALLOW_LOOPBACK_HTTP', false),
    'timeout' => 30,
    'connect_timeout' => 5,
    'queue' => env('ZRA_QUEUE', 'zra'),
    'queue_connection' => env('ZRA_QUEUE_CONNECTION', 'database'),
    'reconciliation_delay_seconds' => 300,
    'max_attempts' => 5,
    'specification' => '1.0.8',
];
