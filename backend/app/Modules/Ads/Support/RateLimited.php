<?php

namespace App\Modules\Ads\Support;

use RuntimeException;

/** A provider (TikTok, Meta) told us to slow down. Queued units release themselves for `retryAfter` seconds instead of failing. */
class RateLimited extends RuntimeException
{
    public function __construct(public readonly int $retryAfter = 60, string $message = 'Provider rate limit, retrying later')
    {
        parent::__construct($message);
    }

    /** Throws when an HTTP status or an error message/code means "too many requests". */
    public static function guard(int $status, ?string $message = null, ?int $metaCode = null, ?string $retryAfter = null): void
    {
        $limited = $status === 429 || in_array($metaCode, [4, 17, 32, 613], true)
            || ($message !== null && preg_match('/too many requests|rate limit|request limit|frequency limit/i', $message));
        if ($limited) {
            throw new self(is_numeric($retryAfter) ? min(900, max(5, (int) $retryAfter)) : 60);
        }
    }
}
