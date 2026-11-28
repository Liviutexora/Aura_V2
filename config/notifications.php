<?php

return [
    'enabled' => env('INTERNAL_NOTIFICATIONS_ENABLED', env('APP_ENV') === 'local'),
    'queue' => 'notifications',
    'batch_size' => 100,
    'max_recipients' => 10000,
    'poll_seconds' => 60,
    'expiry_warning_days' => 3,
];
