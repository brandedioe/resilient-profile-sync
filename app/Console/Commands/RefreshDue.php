<?php
namespace App\Console\Commands;
use App\Jobs\RefreshProfileJob; use App\Models\Profile; use Illuminate\Console\Command;
class RefreshDue extends Command {
 protected $signature='upstream:refresh-due'; protected $description='Dispatch refresh jobs for due profiles (24h if likes>100000 else 72h)';
 public function handle(): int { $n=0; Profile::with('account')->chunkById(200,function($ps)use(&$n){foreach($ps as $p){ if($p->isDue() && RefreshProfileJob::dispatchFor($p)) $n++; }}); $this->info("Dispatched $n refresh jobs."); return self::SUCCESS; }
}
