<?php

namespace Tests\Reproduction;

use App\Models\Profile;
use App\Services\BrokenProfileRefreshHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Correct expectations run against the OLD handler. These are meant to fail. */
class BrokenHandlerTest extends TestCase
{
    use RefreshDatabase;

    public static function cases(): array
    {
        return [
            'new nested format' => [['profile' => ['likes' => 121000], 'revision' => 11], 121000],
            'HTTP 500, empty body' => [null, 121000],
            'HTTP 429, no body' => [null, 121000],
            'older revision arriving last' => [['likes' => 120000, 'revision' => 10], 121000],
        ];
    }

    #[DataProvider('cases')]
    public function test_old_handler(?array $payload, int $expected): void
    {
        $p = Profile::create(['username' => 'samplecreator', 'likes' => 121000, 'revision' => 11]);
        app(BrokenProfileRefreshHandler::class)->handle($p, $payload);
        $this->assertSame($expected, $p->fresh()->likes);
        $this->assertNull($p->fresh()->last_successful_refresh_at, 'bad or late response counted as a refresh');
    }
}
