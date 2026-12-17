<?php
namespace App\Models; use Illuminate\Database\Eloquent\Model;
class ProfileRefreshAttempt extends Model { protected $fillable=['profile_id','job_uuid','attempt_number','status','http_status','duration_ms','revision','error_detail']; public function profile(){return $this->belongsTo(Profile::class);} }
