<?php

return [
    'provider' => env('NWC_ROAD_ROUTING', 'straight_line'),
    'google_fallback' => env('NWC_ROAD_GOOGLE_FALLBACK', false),
    'key_file' => env('NWC_ROUTES_KEY_FILE', '/etc/nwc-staging-routing/google-routes.key'),
    'socket' => env('NWC_ROUTES_SOCKET', ''),
];
