<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Services\Upstream\FixtureTransport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class CrashTest extends Command
{
    protected $signature = 'upstream:crash-test';
    protected $description = 'SIGKILL a real worker after its DB write and watch Redis redeliver the job';

    public function handle(): int
    {
        Profile::where('username', 'crash-test')->delete();
        $p = Profile::create(['username' => 'crash-test', 'likes' => 120000, 'revision' => 10]);
        FixtureTransport::scenario($p->username, ['payload' => ['profile' => ['likes' => 121000], 'revision' => 11]]);
        Cache::put("crash_after_write:{$p->id}", true, 600);

        $start = microtime(true);
        RefreshProfileJob::dispatchFor($p);
        $seen = 0;
        while (microtime(true) - $start < 90) {
            foreach ($p->attempts()->orderBy('id')->get()->slice($seen) as $a) {
                $this->line(sprintf('%5.1fs  execution %d: %s (job %s)', microtime(true) - $start, ++$seen, $a->status, $a->job_uuid));
            }
            if ($seen >= 2 && ! $p->fresh()->refresh_pending) {
                break;
            }
            usleep(200_000);
        }
        $p->refresh();
        $this->info("likes={$p->likes} revision={$p->revision} profiles=".Profile::where('username', 'crash-test')->count().' pending='.var_export($p->refresh_pending, true));

        return $seen >= 2 ? self::SUCCESS : self::FAILURE;
    }
}
