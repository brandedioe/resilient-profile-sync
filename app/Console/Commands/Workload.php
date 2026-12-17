<?php

namespace App\Console\Commands;

use App\Jobs\BrokenRefreshJob;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Models\UpstreamAccount;
use App\Services\Upstream\FixtureTransport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;

class Workload extends Command
{
    protected $signature = 'upstream:workload {--window=6 : seconds account A keeps failing}';
    protected $description = 'Same workload through real Horizon workers, before and after the fix';

    public function handle(MasterSupervisorRepository $masters): int
    {
        if (config('queue.default') !== 'redis' || config('upstream.transport') !== 'fixture' || ! $masters->all()) {
            $this->error('Needs QUEUE_CONNECTION=redis, UPSTREAM_TRANSPORT=fixture and a running `php artisan horizon`.');

            return self::FAILURE;
        }

        $before = $this->phase(false);
        $after = $this->phase(true);

        $this->table(['Metric', 'Before', 'After'], array_map(
            fn ($label) => [$label, $before[$label], $after[$label]], array_keys($before)
        ));
        $this->line('Both phases: 12 jobs for account A then 4 for B, 2 workers, 0.2s upstream latency,');
        $this->line("A fails for {$this->option('window')}s (429; one profile gets an empty 500).");

        return self::SUCCESS;
    }

    private function phase(bool $fixed): array
    {
        Profile::where('username', 'like', 'workload-%')->delete();
        $profiles = [];
        foreach (['a' => 12, 'b' => 4] as $name => $count) {
            $account = UpstreamAccount::updateOrCreate(['name' => "account-$name"], ['queue' => "refresh-account-$name"]);
            Cache::forget("cooldown:account-{$account->id}");
            for ($i = 1; $i <= $count; $i++) {
                $profiles[] = Profile::create([
                    'username' => "workload-$name-$i", 'upstream_account_id' => $account->id,
                    'likes' => 120000, 'revision' => 10,
                ]);
            }
        }

        $failingUntil = microtime(true) + (int) $this->option('window');
        $dispatched = [];
        foreach ($profiles as $p) {
            Cache::forget("metrics:picked:{$p->id}");
            Cache::forget("metrics:done:{$p->id}");
            $isA = str_starts_with($p->username, 'workload-a');
            FixtureTransport::scenario($p->username, [
                'latency' => 0.2,
                'failing_until' => $isA ? $failingUntil : 0,
                'failing_status' => $p->username === 'workload-a-12' ? 500 : 429,
                'payload' => ['profile' => ['likes' => 121000], 'revision' => 11],
            ]);
        }
        foreach ($profiles as $p) {
            $dispatched[$p->id] = microtime(true);
            $fixed ? RefreshProfileJob::dispatchFor($p) : BrokenRefreshJob::dispatch($p->id)->onQueue('refresh-shared');
        }

        $deadline = time() + 120;
        do {
            usleep(200_000);
            $open = array_filter($profiles, fn ($p) => ! Cache::has("metrics:done:{$p->id}"));
        } while ($open && time() < $deadline);

        $max = function (string $account, string $metric) use ($profiles, $dispatched) {
            $values = [];
            foreach ($profiles as $p) {
                if (str_starts_with($p->username, "workload-$account") && ($t = Cache::get("metrics:$metric:{$p->id}"))) {
                    $values[] = $t - $dispatched[$p->id];
                }
            }

            return $values ? number_format(max($values), 1).'s' : 'n/a';
        };

        $rows = DB::table('profiles')->where('username', 'like', 'workload-%');
        $good = fn () => (clone $rows)->where('likes', 121000)->where('revision', 11);
        $attempts = array_sum(array_map(fn ($p) => FixtureTransport::calls($p->username), $profiles));
        $success = $good()->count();

        return [
            'Correct refreshes (of 16)' => $success,
            'Account B correct (of 4)' => $good()->where('username', 'like', 'workload-b-%')->count(),
            'Upstream attempts' => $attempts,
            'Attempts per success' => $success ? number_format($attempts / $success, 2) : 'n/a',
            'Stored likes wiped to 0' => (clone $rows)->where('likes', 0)->count(),
            'Oldest waiting job, A' => $max('a', 'picked'),
            'Oldest waiting job, B' => $max('b', 'picked'),
            'All B jobs finished after' => $max('b', 'done'),
            'All A jobs finished after' => $max('a', 'done'),
            'Unfinished jobs' => count($open),
        ];
    }
}
