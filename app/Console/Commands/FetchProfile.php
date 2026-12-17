<?php

namespace App\Console\Commands;

use App\Models\Profile;
use App\Services\ProfileRefreshService;
use Illuminate\Console\Command;

class FetchProfile extends Command
{
    protected $signature = 'upstream:fetch-profile {username=samplecreator}';
    protected $description = 'Retrieve one profile and print what is stored';

    public function handle(ProfileRefreshService $service): int
    {
        $p = Profile::firstOrCreate(['username' => $this->argument('username')]);
        $result = $service->refresh($p);
        $p->refresh();

        $this->info('transport='.config('upstream.transport')." outcome={$result['outcome']} likes=".($p->likes ?? 'never fetched')." revision={$p->revision}");
        if ($result['error']) {
            $this->error($result['error']);
        }
        if ($p->profile_data) {
            $this->line(json_encode($p->profile_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        return in_array($result['outcome'], ProfileRefreshService::DONE, true) ? self::SUCCESS : self::FAILURE;
    }
}
