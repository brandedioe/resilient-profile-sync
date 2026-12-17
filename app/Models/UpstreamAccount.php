<?php
namespace App\Models; use Illuminate\Database\Eloquent\Model;
class UpstreamAccount extends Model { protected $fillable=['name','queue']; public function profiles(){return $this->hasMany(Profile::class);} }
