<?php

// Never load staging keys in tests or production. The gateway and PHP share this protected file.
$path = '/etc/nwc-staging-realtime/centrifugo.json';
$gateway = env('APP_ENV') === 'staging' && is_readable($path)
    ? json_decode((string) @file_get_contents($path), true) : [];

return [
    'secret' => $gateway['client']['token']['hmac_secret_key'] ?? '',
    'key' => $gateway['http_api']['key'] ?? '',
];
