<?php

namespace App\Modules\Ads\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class TiktokAccount extends Model
{
    use HasUuids;

    protected $table = 'tiktok_accounts';

    protected $guarded = [];

    const CREATED_AT = 'connected_at';

    // Provider tokens are encrypted at rest and never serialized.
    protected $hidden = ['access_token', 'refresh_token'];

    protected $casts = ['access_token' => 'encrypted', 'refresh_token' => 'encrypted', 'token_expires_at' => 'datetime'];

}
