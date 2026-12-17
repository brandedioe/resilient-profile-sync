<?php

namespace App\Jobs;

use App\Models\Profile;
use App\Services\ProfileRefreshService as Service;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class RefreshProfileJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 20;
    public int $maxExceptions = 3;

    public function __construct(public int $profileId) {}

    /**
     * Time limit instead of $tries: releases for cooldown or overlap must not use up
     * the retry budget. Real upstream calls are capped separately in handle().
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(10);
    }

    public function middleware(): array
    {
        // Lock expires after the job timeout but before retry_after (40s).
        return [(new WithoutOverlapping('profile-'.$this->profileId))->releaseAfter(5)->expireAfter(30)];
    }

    public static function queueFor(Profile $p): string
    {
        return config('upstream.queue_shards')[$p->account?->name] ?? ($p->account?->queue ?: 'refresh-default');
    }

    public static function cooldownKey(Profile $p): string
    {
        return 'cooldown:'.($p->upstream_account_id ? "account-{$p->upstream_account_id}" : "profile-{$p->id}");
    }

    public static function dispatchFor(Profile $p): bool
    {
        // Atomic claim; a claim older than 15 minutes is treated as abandoned.
        $claimed = DB::table('profiles')->where('id', $p->id)
            ->where(fn ($q) => $q->where('refresh_pending', false)->orWhere('pending_since', '<', now()->subMinutes(15)))
            ->update(['refresh_pending' => true, 'pending_since' => now()]);
        if (! $claimed) {
            return false;
        }
        self::dispatch($p->id)->onQueue(self::queueFor($p));

        return true;
    }

    public function handle(Service $service): void
    {
        if (! $profile = Profile::with('account')->find($this->profileId)) {
            return;
        }
        $uuid = $this->job?->uuid();
        Cache::add("metrics:picked:{$profile->id}", microtime(true), 3600);

        $key = self::cooldownKey($profile);
        $wait = (float) Cache::get($key, 0) - microtime(true);
        if ($wait > 0) {
            Log::info('profile.refresh.cooldown', Service::context($profile, $uuid) + ['wait_s' => round($wait, 1)]);
            $this->release((int) ceil($wait) + random_int(0, 1));

            return;
        }

        $attempt = $profile->attempts()->where('job_uuid', $uuid)->count() + 1;
        $result = $service->refresh($profile, $attempt, $uuid);
        $this->crashForTest($profile);

        if (in_array($result['outcome'], Service::DONE, true)) {
            $service->clearPending($profile);
            Cache::put("metrics:done:{$profile->id}", microtime(true), 3600);

            return;
        }

        if (in_array($result['outcome'], Service::RETRYABLE, true) && $attempt < config('upstream.max_upstream_attempts')) {
            $delay = Service::retryDelaySeconds($result['outcome'], $attempt, $result['retry_after']);
            if ($result['outcome'] === 'rate_limited') {
                Cache::put($key, microtime(true) + $delay, $delay);
            }
            $this->release($delay); // never sleep in a worker

            return;
        }

        // Permanent or exhausted: must show up in failed_jobs, not as completed.
        $service->clearPending($profile);
        Cache::put("metrics:done:{$profile->id}", microtime(true), 3600);
        $this->fail(new RuntimeException("Refresh failed: {$result['outcome']} after $attempt attempt(s)"));
    }

    public function failed(?\Throwable $e): void
    {
        if ($profile = Profile::find($this->profileId)) {
            app(Service::class)->clearPending($profile);
        }
    }

    /** Used only by upstream:crash-test: die after the DB write, before the ack. */
    private function crashForTest(Profile $profile): void
    {
        if (app()->environment('local') && Cache::pull("crash_after_write:{$profile->id}")) {
            Log::warning('crash_test.sigkill', Service::context($profile, $this->job?->uuid()));
            posix_kill(getmypid(), SIGKILL);
        }
    }
}
