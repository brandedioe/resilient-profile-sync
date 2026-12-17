<?php

namespace App\Jobs;

use App\Models\Profile;
use App\Services\BrokenProfileRefreshHandler;
use App\Services\Upstream\UpstreamClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/** The "before" system, used only by the workload command. */
class BrokenRefreshJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $profileId) {}

    public function handle(UpstreamClient $client, BrokenProfileRefreshHandler $broken): void
    {
        $profile = Profile::findOrFail($this->profileId);
        Cache::add("metrics:picked:{$profile->id}", microtime(true), 3600);
        $broken->handle($profile, $client->fetch($profile->username)->payload);
        Cache::put("metrics:done:{$profile->id}", microtime(true), 3600);
    }
}
