<?php

namespace App\Modules\Ads\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class BcConnection extends Model
{
    use HasUuids;

    protected $table = 'bc_connections';

    protected $guarded = [];

    public $timestamps = false;

    protected $hidden = ['access_token', 'refresh_token'];

    protected $casts = ['access_token' => 'encrypted', 'refresh_token' => 'encrypted', 'token_expires_at' => 'datetime', 'selected_bc_ids' => 'array'];

}
