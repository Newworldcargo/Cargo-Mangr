<?php

return [
    // Enable only after the additive evidence migration and compatible device builds.
    'piece_checks' => (bool) env('NWC_CUSTODY_PIECE_CHECKS', false),
    'incident_minutes' => max(1, (int) env('NWC_INCIDENT_REVIEW_MINUTES', 30)),
    'support_minutes' => max(1, (int) env('NWC_SUPPORT_REVIEW_MINUTES', 30)),
    // Explicit, reviewed records only. Never infer a vehicle from an application or a hotline from a staff phone.
    'branches' => json_decode((string) env('NWC_MOBILE_BRANCH_CONTACTS', '{}'), true) ?: [],
    'vehicles' => json_decode((string) env('NWC_MOBILE_DRIVER_VEHICLES', '{}'), true) ?: [],
];
