<?php

namespace App\Services\Upstream;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;

class UpstreamClient
{
    public function fetch(string $username): UpstreamResult
    {
        return config('upstream.transport') === 'live'
            ? $this->live($username)
            : app(FixtureTransport::class)->fetch($username);
    }

    /**
     * Loads the public profile page in headless Chromium and reads the profile JSON
     * the page itself requests. No login, no request forging, no challenge solving.
     */
    private function live(string $username): UpstreamResult
    {
        $requestedAtMs = (int) floor(microtime(true) * 1000);

        try {
            $process = Process::timeout(config('upstream.process_timeout'))->env([
                'UPSTREAM_BASE_URL' => config('upstream.base_url'),
                'FETCH_TIMEOUT_MS' => (string) config('upstream.browser_timeout_ms'),
                'CHROMIUM_PATH' => (string) config('upstream.chromium_path'),
            ])->run(['node', base_path('browser/fetch-profile.mjs'), $username]);
        } catch (ProcessTimedOutException) {
            return new UpstreamResult(0);
        }

        $out = json_decode($process->output(), true);
        if (! is_array($out) || ! isset($out['status'])) {
            return new UpstreamResult(-1);
        }

        return new UpstreamResult(
            $out['status'],
            $this->mapUser($out['body'] ?? null, $username, $requestedAtMs),
            is_numeric($out['retryAfter'] ?? null) ? (int) $out['retryAfter'] : null,
        );
    }

    /**
     * Upstream calls likes "favoritedCount" and sends no revision, so the time the
     * request started is used to order live responses.
     */
    public function mapUser(mixed $user, string $username, int $requestedAtMs): ?array
    {
        if (! is_array($user) || strcasecmp((string) ($user['username'] ?? ''), $username) !== 0) {
            return null;
        }

        unset($user['likes']);
        if (array_key_exists('favoritedCount', $user)) {
            $user['likes'] = $user['favoritedCount'];
        }

        return ['profile' => $user, 'revision' => $requestedAtMs];
    }
}
