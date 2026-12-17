<?php
return [
    'transport' => env('UPSTREAM_TRANSPORT', 'fixture'), // fixture | live
    'base_url' => env('UPSTREAM_BASE_URL', 'https://upstream.com'),
    'browser_timeout_ms' => (int) env('UPSTREAM_BROWSER_TIMEOUT_MS', 12000),
    'process_timeout' => 17, // browser 12s < process 17s < job 20s < supervisor 25s < retry_after 40s
    'chromium_path' => env('CHROMIUM_PATH'),
    'max_upstream_attempts' => 5,
    // [min, max] seconds for the first retry; doubles per attempt.
    'backoff' => [
        'rate_limited' => [(int) env('BACKOFF_429_MIN', 5), (int) env('BACKOFF_429_MAX', 15)],
        'transient' => [(int) env('BACKOFF_5XX_MIN', 3), (int) env('BACKOFF_5XX_MAX', 10)],
    ],
    'queue_shards' => ['account-a' => 'refresh-account-a', 'account-b' => 'refresh-account-b'],
];
