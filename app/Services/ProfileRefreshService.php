<?php

namespace App\Services;

use App\Exceptions\InvalidProfilePayload;
use App\Models\Profile;
use App\Models\ProfileRefreshAttempt;
use App\Services\Upstream\UpstreamClient;
use App\Services\Upstream\ProfileResponseNormalizer;
use App\Services\Upstream\UpstreamResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProfileRefreshService
{
    public const DONE = ['success', 'unchanged', 'stale_revision'];
    public const RETRYABLE = ['rate_limited', 'transient_error', 'timeout'];

    public function __construct(private UpstreamClient $client, private ProfileResponseNormalizer $normalizer) {}

    public static function classify(int $status): string
    {
        return match (true) {
            $status === 200 => 'success',
            $status === 429 => 'rate_limited',
            $status === 0, $status === 408 => 'timeout',
            $status === -1, $status >= 500 => 'transient_error',
            default => 'permanent_error',
        };
    }

    public static function retryDelaySeconds(string $kind, int $attempt, ?int $retryAfter = null): int
    {
        if ($retryAfter > 0) {
            return min($retryAfter, 300);
        }
        [$min, $max] = config('upstream.backoff.'.($kind === 'rate_limited' ? 'rate_limited' : 'transient'));

        return min(120, random_int($min, $max) * (2 ** max(0, $attempt - 1)));
    }

    public function refresh(Profile $profile, int $attempt = 1, ?string $jobUuid = null): array
    {
        $start = microtime(true);
        $result = $this->client->fetch($profile->username);

        return $this->applyResult($profile, $result, $attempt, $jobUuid, $start);
    }

    public function applyResult(Profile $profile, UpstreamResult $result, int $attempt = 1, ?string $jobUuid = null, ?float $start = null): array
    {
        $outcome = self::classify($result->status);
        $error = $outcome === 'success' ? null : "upstream status {$result->status}";
        $data = null;

        if ($outcome === 'success') {
            try {
                $data = $this->normalizer->normalize($result->payload);
                $outcome = $this->store($profile, $data, $result->payload);
                if ($outcome === 'revision_conflict') {
                    $error = 'same revision with different likes';
                }
            } catch (InvalidProfilePayload $e) {
                [$outcome, $error] = ['invalid_payload', $e->getMessage()];
            }
        }

        // A failure only touches the attempt and error columns.
        $changes = ['last_attempt_at' => now(), 'updated_at' => now()];
        if ($error !== null) {
            $changes += ['last_error_at' => now(), 'last_error_code' => $outcome, 'last_error_message' => $error];
        }
        DB::table('profiles')->where('id', $profile->id)->update($changes);

        $duration = (int) round((microtime(true) - ($start ?? microtime(true))) * 1000);
        ProfileRefreshAttempt::create([
            'profile_id' => $profile->id, 'job_uuid' => $jobUuid, 'attempt_number' => $attempt,
            'status' => $outcome, 'http_status' => $result->status > 0 ? $result->status : null,
            'duration_ms' => $duration, 'revision' => $data['revision'] ?? null, 'error_detail' => $error,
        ]);

        Log::log($error === null ? 'info' : 'warning', 'profile.refresh', self::context($profile, $jobUuid, $attempt) + [
            'outcome' => $outcome, 'http_status' => $result->status, 'duration_ms' => $duration,
        ]);

        if ($outcome === 'success') {
            try {
                $profile->refresh()->searchable();
            } catch (\Throwable $e) {
                Log::warning('scout.index_failed', ['profile_id' => $profile->id, 'error' => $e->getMessage()]);
            }
        }

        return ['outcome' => $outcome, 'retry_after' => $result->retryAfter, 'error' => $error];
    }

    public static function context(Profile $profile, ?string $jobUuid, ?int $attempt = null): array
    {
        return [
            'account_id' => $profile->upstream_account_id, 'profile_id' => $profile->id,
            'username' => $profile->username, 'job_uuid' => $jobUuid, 'attempt' => $attempt,
        ];
    }

    public function clearPending(Profile $profile): void
    {
        DB::table('profiles')->where('id', $profile->id)
            ->update(['refresh_pending' => false, 'pending_since' => null]);
    }

    /** Conditional updates, so concurrent workers cannot move data backwards. */
    private function store(Profile $profile, array $data, array $payload): string
    {
        $row = fn () => DB::table('profiles')->where('id', $profile->id);
        $fresh = ['last_successful_refresh_at' => now(), 'last_error_at' => null, 'last_error_code' => null, 'last_error_message' => null];

        if ($row()->where('revision', '<', $data['revision'])->update($fresh + [
            'likes' => $data['likes'], 'revision' => $data['revision'],
            'profile_data' => json_encode($payload['profile'] ?? $payload),
        ])) {
            return 'success';
        }

        // Same data again (unchanged profile, or a replay) is still a good refresh.
        if ($row()->where('revision', $data['revision'])->where('likes', $data['likes'])->update($fresh)) {
            return 'unchanged';
        }

        return (int) $row()->value('revision') === $data['revision'] ? 'revision_conflict' : 'stale_revision';
    }
}
