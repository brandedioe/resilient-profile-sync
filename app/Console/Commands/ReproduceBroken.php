<?php
namespace App\Console\Commands;
use App\Models\Profile; use App\Services\BrokenProfileRefreshHandler; use App\Services\Upstream\UpstreamResult; use App\Services\ProfileRefreshService;
use Illuminate\Console\Command;
class ReproduceBroken extends Command {
 protected $signature='upstream:reproduce-broken';
 protected $description='Reproduce incident with broken handler, then show fixed handler on same data';
 public function handle(BrokenProfileRefreshHandler $broken, ProfileRefreshService $svc): int {
  $p=Profile::updateOrCreate(['username'=>'repro-profile'],['likes'=>120000,'revision'=>10,'last_successful_refresh_at'=>now()->subDay()]);
  $this->info("Stored before: likes={$p->likes} revision={$p->revision}");
  $broken->handle($p,['profile'=>['likes'=>121000],'revision'=>11]); $p->refresh();
  $this->error("BROKEN handler on nested format: likes={$p->likes} revision={$p->revision} last_successful_refresh_at={$p->last_successful_refresh_at}  <-- valid 120000 erased to 0, marked success");
  // restore and apply fixed
  $p->update(['likes'=>120000,'revision'=>10]);
  $out=$svc->applyResult($p,new UpstreamResult(200,['profile'=>['likes'=>121000],'revision'=>11]));
  $p->refresh(); $this->info("FIXED handler: outcome={$out['outcome']} likes={$p->likes} revision={$p->revision}");
  $out2=$svc->applyResult($p,new UpstreamResult(500));
  $p->refresh(); $this->info("FIXED handler on HTTP 500 empty body: outcome={$out2['outcome']} likes={$p->likes} revision={$p->revision} (preserved)");
  return self::SUCCESS;
 }
}
