<?php

namespace App\Modules\Leads\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Message extends Model
{
    use HasUuids;

    protected $table = 'messages';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['created_at' => 'datetime'];

    // Stamped in PHP (not the DB default) so messages written in one transaction still sort in order.
    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->created_at ??= now());
    }

    /** Inserts unless the external_id was already stored (duplicate webhook delivery). Null when it was a duplicate. */
    public static function insertOnce(array $attrs): ?self
    {
        $attrs += ['id' => (string) Str::uuid(), 'created_at' => now()];

        return DB::table('messages')->insertOrIgnore($attrs) ? self::find($attrs['id']) : null;
    }
}
