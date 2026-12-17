<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Models\UpstreamAccount;
use App\Services\Upstream\FixtureTransport;
use App\Services\Upstream\UpstreamClient;
use App\Services\Upstream\UpstreamResult;
use App\Services\ProfileRefreshService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProfileRefreshTest extends TestCase
{
    use RefreshDatabase;

    private function profile(array $attributes = []): Profile
    {
        return Profile::create($attributes + [
            'username' => 'samplecreator', 'likes' => 120000, 'revision' => 10,
            'last_successful_refresh_at' => now()->subDays(4),
        ]);
    }

    private function apply(Profile $p, int $status, mixed $payload = null): string
    {
        return app(ProfileRefreshService::class)->applyResult($p, new UpstreamResult($status, $payload))['outcome'];
    }

    private function run_job(Profile $p): RefreshProfileJob
    {
        $job = (new RefreshProfileJob($p->id))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    }

    public function test_both_formats_are_accepted(): void
    {
        $p = $this->profile(['likes' => 1, 'revision' => 1]);
        $this->assertSame('success', $this->apply($p, 200, ['likes' => 120000, 'revision' => 10]));
        $this->assertSame('success', $this->apply($p, 200, ['profile' => ['likes' => 121000], 'revision' => 11]));
        $this->assertSame(121000, $p->fresh()->likes);
    }

    public static function failures(): array
    {
        return [
            'missing likes' => [200, ['revision' => 11]],
            'negative' => [200, ['profile' => ['likes' => -1], 'revision' => 11]],
            'non-numeric' => [200, ['profile' => ['likes' => 'many'], 'revision' => 11]],
            'boolean' => [200, ['profile' => ['likes' => true], 'revision' => 11]],
            'missing revision' => [200, ['likes' => 5]],
            'malformed body' => [200, null],
            'empty 500' => [500, null],
            '429' => [429, null],
            'timeout' => [0, null],
        ];
    }

    #[DataProvider('failures')]
    public function test_failure_keeps_last_valid_data(int $status, ?array $payload): void
    {
        $p = $this->profile();
        $before = $p->last_successful_refresh_at->timestamp;
        $this->assertNotContains($this->apply($p, $status, $payload), ProfileRefreshService::DONE);
        $p->refresh();
        $this->assertSame([120000, 10, $before], [$p->likes, $p->revision, $p->last_successful_refresh_at->timestamp]);
        $this->assertNotNull($p->last_attempt_at);
        $this->assertNotNull($p->last_error_code);
    }

    public function test_explicit_zero_is_valid(): void
    {
        $p = $this->profile();
        $this->assertSame('success', $this->apply($p, 200, ['profile' => ['likes' => 0], 'revision' => 11]));
        $this->assertSame(0, $p->fresh()->likes);
    }

    public function test_older_response_arriving_last_is_ignored(): void
    {
        $p = $this->profile();
        $this->apply($p, 200, ['profile' => ['likes' => 121000], 'revision' => 11]);
        $this->assertSame('stale_revision', $this->apply($p, 200, ['likes' => 120000, 'revision' => 10]));
        $this->assertSame(121000, $p->fresh()->likes);
    }

    public function test_unchanged_profile_counts_as_refreshed(): void
    {
        $p = $this->profile();
        $this->assertTrue($p->isDue());
        $this->assertSame('unchanged', $this->apply($p, 200, ['likes' => 120000, 'revision' => 10]));
        $this->assertFalse($p->fresh()->isDue());
        $this->assertSame('revision_conflict', $this->apply($p, 200, ['likes' => 5, 'revision' => 10]));
        $this->assertSame(120000, $p->fresh()->likes);
    }

    public function test_replaying_a_job_after_its_write_changes_nothing(): void
    {
        $p = $this->profile();
        $this->run_job($p);
        $this->run_job($p);
        $this->assertSame(['success', 'unchanged'], $p->attempts()->orderBy('id')->pluck('status')->all());
        $this->assertSame([121000, 11, 1], [$p->fresh()->likes, $p->fresh()->revision, Profile::count()]);
    }

    public function test_429_releases_and_cools_down_the_whole_account(): void
    {
        $account = UpstreamAccount::create(['name' => 'account-a', 'queue' => 'refresh-account-a']);
        $first = $this->profile(['username' => 'a1', 'upstream_account_id' => $account->id]);
        $second = $this->profile(['username' => 'a2', 'upstream_account_id' => $account->id]);
        FixtureTransport::scenario('a1', ['failing_until' => microtime(true) + 60, 'failing_status' => 429]);

        $this->run_job($first)->assertReleased();
        $this->run_job($second)->assertReleased();
        $this->assertSame(0, FixtureTransport::calls('a2'));
    }

    public function test_permanent_and_exhausted_jobs_fail_instead_of_completing(): void
    {
        $this->run_job($this->profile(['username' => 'no-such-profile']))->assertFailed();

        $p = $this->profile(['username' => 'down']);
        FixtureTransport::scenario('down', ['failing_until' => microtime(true) + 60, 'failing_status' => 500]);
        for ($i = 1; $i < 5; $i++) {
            $this->run_job($p)->assertReleased();
        }
        $this->run_job($p)->assertFailed();
        $this->assertFalse($p->fresh()->refresh_pending);
    }

    public function test_pending_work_is_not_scheduled_twice(): void
    {
        Queue::fake();
        $p = $this->profile();
        $this->assertTrue(RefreshProfileJob::dispatchFor($p));
        $this->assertFalse(RefreshProfileJob::dispatchFor($p));
        Queue::assertPushed(RefreshProfileJob::class, 1);
    }

    public function test_cadence_boundary(): void
    {
        foreach ([100001 => 24, 100000 => 72, 99999 => 72] as $likes => $hours) {
            $this->assertSame($hours, (new Profile(['likes' => $likes]))->refreshIntervalHours());
        }
    }

    public function test_live_user_object_is_mapped(): void
    {
        $client = app(UpstreamClient::class);
        $mapped = $client->mapUser(['username' => 'samplecreator', 'name' => 'M', 'favoritedCount' => 7], 'samplecreator', 123);
        $this->assertSame([7, 'M', 123], [$mapped['profile']['likes'], $mapped['profile']['name'], $mapped['revision']]);
        $this->assertNull($client->mapUser(['username' => 'someone-else', 'favoritedCount' => 7], 'samplecreator', 1));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }
}
