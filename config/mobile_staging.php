<?php

// Explicit synthetic account approval. Empty lists deny all access.
return [
    'verify' => [
        'account' => env('NWC_STAGING_VERIFY_ACCOUNT'),
        'token' => env('NWC_STAGING_VERIFY_TOKEN'),
        'service' => env('NWC_STAGING_VERIFY_SERVICE'),
        'recipients' => json_decode((string) env('NWC_STAGING_VERIFY_RECIPIENTS', '{}'), true) ?: [],
    ],
    'application_invites' => json_decode((string) env('NWC_STAGING_APPLICATION_INVITES', '{}'), true) ?: [],
    'otp_users' => json_decode((string) env('NWC_STAGING_OTP_USERS', '{}'), true) ?: [],
    'smtp' => [
        'to' => env('NWC_STAGING_OTP_TO'),
        'from' => env('NWC_STAGING_OTP_FROM'),
        'host' => env('NWC_STAGING_OTP_HOST'),
        'port' => (int) env('NWC_STAGING_OTP_PORT', 587),
        'username' => env('NWC_STAGING_OTP_USERNAME'),
        'password' => env('NWC_STAGING_OTP_PASSWORD'),
    ],
    'agent' => array_map('trim', explode(',', (string) env('NWC_STAGING_AGENT_USER_IDS', ''))),
    'driver' => array_map('trim', explode(',', (string) env('NWC_STAGING_DRIVER_USER_IDS', ''))),
];
