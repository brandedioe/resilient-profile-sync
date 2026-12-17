<?php

namespace App\Services\Upstream;

class UpstreamResult
{
    // status 0 = timeout, -1 = network or browser error
    public function __construct(public int $status, public mixed $payload = null, public ?int $retryAfter = null) {}
}
