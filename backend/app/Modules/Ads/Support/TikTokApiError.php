<?php

namespace App\Modules\Ads\Support;

use RuntimeException;

class TikTokApiError extends RuntimeException
{
    public function __construct(public readonly string $path, public readonly int $apiCode, string $message)
    {
        parent::__construct("{$path}: {$message}");
    }

    // 40001 = the stored token lacks a scope the call needs.
    public function isScopeError(): bool
    {
        return $this->apiCode === 40001;
    }
}
