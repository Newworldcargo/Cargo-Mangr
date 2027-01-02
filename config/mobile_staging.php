<?php

// Explicit database account approval. Empty lists deny all access.
return [
    // Explicitly identified inactive reference cards may be ignored for estimates only.
    'import_reference_ids' => array_filter(explode(',', (string) env('NWC_STAGING_IMPORT_REFERENCE_IDS', ''))),
    'linked_client_id' => env('NWC_STAGING_LINKED_CLIENT_ID'),
    // Explicit, customer-only staging enrollments keyed by "owner_id:client_id" with the exact email.
    'customer_enrollments' => json_decode((string) env('NWC_STAGING_CUSTOMER_ENROLLMENTS', '{}'), true),
    'driver_delivery_user_id' => env('NWC_STAGING_DRIVER_DELIVERY_USER_ID'),
    'google_clients' => [
        'customer' => env('NWC_STAGING_GOOGLE_CUSTOMER_CLIENT_ID'),
        'agent' => env('NWC_STAGING_GOOGLE_AGENT_CLIENT_ID'),
        'driver' => env('NWC_STAGING_GOOGLE_DRIVER_CLIENT_ID'),
    ],
    'verify' => [
        'account' => env('NWC_STAGING_VERIFY_ACCOUNT'),
        'token' => env('NWC_STAGING_VERIFY_TOKEN'),
        'service' => env('NWC_STAGING_VERIFY_SERVICE'),
        'recipients' => json_decode((string) env('NWC_STAGING_VERIFY_RECIPIENTS', '{}'), true) ?: [],
    ],
    'application_invites' => json_decode((string) env('NWC_STAGING_APPLICATION_INVITES', '{}'), true) ?: [],
    'otp_users' => json_decode((string) env('NWC_STAGING_OTP_USERS', '{}'), true) ?: [],
    'smtp' => [
        'from' => env('NWC_STAGING_OTP_FROM'),
        'host' => env('NWC_STAGING_OTP_HOST'),
        'port' => (int) env('NWC_STAGING_OTP_PORT', 587),
        'username' => env('NWC_STAGING_OTP_USERNAME'),
        'password' => env('NWC_STAGING_OTP_PASSWORD'),
    ],
    'agent' => array_map('trim', explode(',', (string) env('NWC_STAGING_AGENT_USER_IDS', ''))),
    'driver' => array_map('trim', explode(',', (string) env('NWC_STAGING_DRIVER_USER_IDS', ''))),
];
