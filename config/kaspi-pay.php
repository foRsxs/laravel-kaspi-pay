<?php

declare(strict_types=1);

return [
    'app' => [
        'version' => env('KASPI_PAY_APP_VERSION'),
        'build' => env('KASPI_PAY_APP_BUILD'),
    ],
    'http' => [
        'timeout' => max(1, (int) env('KASPI_PAY_HTTP_TIMEOUT', 15)),
        'connect_timeout' => max(1, (int) env('KASPI_PAY_CONNECT_TIMEOUT', 5)),
    ],
    'qr' => [
        'latitude' => env('KASPI_PAY_QR_LATITUDE'),
        'longitude' => env('KASPI_PAY_QR_LONGITUDE'),
    ],
    'poll' => [
        'enabled' => (bool) env('KASPI_PAY_POLL_ENABLED', false),
        'interval' => max(5, (int) env('KASPI_PAY_POLL_INTERVAL', 5)),
        'batch_size' => max(1, (int) env('KASPI_PAY_POLL_BATCH_SIZE', 20)),
    ],
];
