<?php

namespace App\Modules\Money\Services;

use Illuminate\Support\Facades\DB;

class Locks
{
    /** Serialises everything that uses the same key until the surrounding transaction ends. */
    public static function take(string $key): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
    }

    /** SUM of a decimal column over the last $interval, as a numeric string. */
    public static function sumSince($query, string $interval): string
    {
        return (string) ($query->whereRaw("created_at >= now() - interval '{$interval}'")->sum('amount') ?? 0);
    }
}
