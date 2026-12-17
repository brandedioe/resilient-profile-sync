<?php
namespace App\Services;
use App\Models\Profile;
/** Intentionally broken handler, kept only to reproduce the incident. Never use in production path. */
class BrokenProfileRefreshHandler {
 public function handle(Profile $profile, mixed $payload): void {
  $likes=is_array($payload)?($payload['likes']??0):0;
  $profile->update(['likes'=>$likes,'last_successful_refresh_at'=>now(),'last_attempt_at'=>now()]);
 }
}
