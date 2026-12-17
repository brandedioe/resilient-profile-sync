<?php
namespace App\Models; use Illuminate\Database\Eloquent\Model; use Laravel\Scout\Searchable;
class Profile extends Model {
 use Searchable;
 protected $fillable=['upstream_account_id','username','likes','revision','profile_data','last_attempt_at','last_successful_refresh_at','last_error_at','last_error_code','last_error_message','refresh_pending','pending_since'];
 protected $casts=['likes'=>'integer','revision'=>'integer','profile_data'=>'array','refresh_pending'=>'boolean','last_attempt_at'=>'datetime','last_successful_refresh_at'=>'datetime','last_error_at'=>'datetime','pending_since'=>'datetime'];
 public function account(){return $this->belongsTo(UpstreamAccount::class,'upstream_account_id');}
 public function attempts(){return $this->hasMany(ProfileRefreshAttempt::class);}
 public function toSearchableArray(): array {return ['username'=>$this->username,'likes'=>$this->likes];}
 public function refreshIntervalHours(): int { return ($this->likes ?? 0) > 100000 ? 24 : 72; }
 public function isDue(): bool {
   if($this->refresh_pending && $this->pending_since && $this->pending_since->gt(now()->subMinutes(15))) return false;
   if(!$this->last_successful_refresh_at) return true;
   return $this->last_successful_refresh_at->lte(now()->subHours($this->refreshIntervalHours()));
 }
}
