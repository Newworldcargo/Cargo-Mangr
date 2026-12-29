<?php

// Explicit synthetic account approval. Empty lists deny all access.
return [
    'agent' => array_map('trim', explode(',', (string) env('NWC_STAGING_AGENT_USER_IDS', ''))),
    'driver' => array_map('trim', explode(',', (string) env('NWC_STAGING_DRIVER_USER_IDS', ''))),
];
