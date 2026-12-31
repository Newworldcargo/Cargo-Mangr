<?php

return [
    'provider' => env('NWC_ROAD_ROUTING', 'straight_line'),
    'key_file' => env('NWC_ROUTES_KEY_FILE', '/etc/nwc-staging-routing/google-routes.key'),
    'socket' => env('NWC_ROUTES_SOCKET', ''),
];
