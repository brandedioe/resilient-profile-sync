<?php
namespace App\Services\Upstream;
use App\Exceptions\InvalidProfilePayload;
class ProfileResponseNormalizer {
 /** @return array{likes:int,revision:int} */
 public function normalize(mixed $payload): array {
  if(!is_array($payload)) throw new InvalidProfilePayload('Malformed payload: expected JSON object.');
  $hasTop=array_key_exists('likes',$payload);
  $hasNested=is_array($payload['profile']??null)&&array_key_exists('likes',$payload['profile']);
  if(!$hasTop && !$hasNested) throw new InvalidProfilePayload('Missing required likes field.');
  $raw=$hasNested?$payload['profile']['likes']:$payload['likes'];
  $likes=$this->validNonNegativeInt($raw,'likes');
  $revRaw=$payload['revision']??($payload['profile']['revision']??null);
  if($revRaw===null) throw new InvalidProfilePayload('Missing required revision field.');
  $revision=$this->validNonNegativeInt($revRaw,'revision');
  if($revision===0) throw new InvalidProfilePayload('Revision must be positive.');
  return ['likes'=>$likes,'revision'=>$revision];
 }
 private function validNonNegativeInt(mixed $v,string $field): int {
  if(is_bool($v)||is_array($v)||is_object($v)||$v===null) throw new InvalidProfilePayload("$field must be a non-negative integer.");
  if(is_float($v)) { if(floor($v)!==$v) throw new InvalidProfilePayload("$field must be an integer."); $v=(int)$v; }
  if(is_string($v)) { $v=trim($v); if(!preg_match('/^-?\d+$/',$v)) throw new InvalidProfilePayload("$field must be a non-negative integer."); $v=(int)$v; }
  if(!is_int($v)||$v<0) throw new InvalidProfilePayload("$field must be a non-negative integer.");
  return $v;
 }
}
