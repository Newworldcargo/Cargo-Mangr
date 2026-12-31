<?php

return [
    'enabled' => env('NWC_MATCHING_ENABLED', false),
    'automatic' => env('NWC_MATCHING_AUTO', false),
    'fleet' => json_decode(env('NWC_MATCHING_FLEET', '{}'), true) ?: [],
    'hubs' => json_decode(env('NWC_MATCHING_HUBS', '{}'), true) ?: [],
    'warehouses' => json_decode(env('NWC_MATCHING_WAREHOUSES', '{}'), true) ?: [],
    'radius_m' => (int) env('NWC_MATCHING_RADIUS_M', 5000),
    'credentials' => '/etc/nwc-staging-matching',
];
