<?php

// Only the staging FPM pool and the private location service share this socket.
return [
    'socket' => env('APP_ENV') === 'staging' ? '/run/nwc-staging-location/redis.sock' : null,
    'autoload' => '/usr/local/lib/nwc-staging/location/Predis/autoload.php',
];
