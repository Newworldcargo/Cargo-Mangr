<?php

return [
    // Explicit, reviewed records only. Never infer a vehicle from an application or a hotline from a staff phone.
    'branches' => json_decode((string) env('NWC_MOBILE_BRANCH_CONTACTS', '{}'), true) ?: [],
    'vehicles' => json_decode((string) env('NWC_MOBILE_DRIVER_VEHICLES', '{}'), true) ?: [],
];
