<?php

namespace App\Services\Upstream;

use Illuminate\Support\Facades\Cache;

/** Deterministic upstream. Scenarios live in the cache so Horizon workers see them. */
class FixtureTransport
{
    public static function scenario(string $username, array $scenario): void
    {
        Cache::put("fixture:scenario:$username", $scenario, 3600);
        Cache::forget("fixture:calls:$username");
    }

    public static function calls(string $username): int
    {
        return (int) Cache::get("fixture:calls:$username", 0);
    }

    public function fetch(string $username): UpstreamResult
    {
        Cache::add("fixture:calls:$username", 0, 3600);
        Cache::increment("fixture:calls:$username");

        if ($s = Cache::get("fixture:scenario:$username")) {
            usleep((int) (($s['latency'] ?? 0) * 1_000_000));

            return microtime(true) < ($s['failing_until'] ?? 0)
                ? new UpstreamResult($s['failing_status'])
                : new UpstreamResult(200, $s['payload']);
        }

        $file = base_path('tests/Fixtures/upstream/'.basename($username).'-nested.json');

        // Unknown profiles are never given made-up data.
        return is_file($file)
            ? new UpstreamResult(200, json_decode(file_get_contents($file), true))
            : new UpstreamResult(404);
    }
}
