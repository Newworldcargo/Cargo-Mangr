<?php

return [
    'enabled' => env('NWC_MATCHING_ENABLED', false),
    'rider_payment' => env('NWC_RIDER_PAYMENT','prepaid'),
    'automatic' => env('NWC_MATCHING_AUTO', false),
    'road_demand' => env('NWC_MATCHING_ROAD_DEMAND', false),
    'road_fleet' => env('NWC_MATCHING_ROAD_FLEET', false),
    'road_speed_kph' => env('NWC_MATCHING_ROAD_SPEED_KPH', 30),
    'mobile_checkins' => env('NWC_MATCHING_MOBILE_CHECKINS', false),
    'fleet' => json_decode(env('NWC_MATCHING_FLEET', '{}'), true) ?: [],
    'hubs' => json_decode(env('NWC_MATCHING_HUBS', '{}'), true) ?: [],
    'warehouses' => json_decode(env('NWC_MATCHING_WAREHOUSES', '{}'), true) ?: [],
    'radius_m' => (int) env('NWC_MATCHING_RADIUS_M', 5000),
    'credentials' => '/etc/nwc-staging-matching',
];
