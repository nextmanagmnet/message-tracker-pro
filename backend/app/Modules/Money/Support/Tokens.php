<?php

namespace App\Modules\Money\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

// tiktok_accounts.access_token belongs to the TikTok module and is expected to use Laravel's 'encrypted' cast
// (= Crypt::encryptString). Read/write it the same way; a plain value (imported or test data) is passed through.
class Tokens
{
    public static function reveal(?string $v): ?string
    {
        try {
            return $v === null ? null : Crypt::decryptString($v);
        } catch (DecryptException) {
            return $v;
        }
    }

    public static function seal(string $v): string
    {
        return Crypt::encryptString($v);
    }
}
