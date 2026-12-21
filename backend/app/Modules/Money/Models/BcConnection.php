<?php

namespace App\Modules\Money\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class BcConnection extends Model
{
    use HasUuids;

    protected $hidden = ['access_token', 'refresh_token']; // tokens never leave the server

    protected $table = 'bc_connections';

    public $timestamps = false; // created_at / updated_at come from the column defaults

    protected $guarded = [];

    protected $casts = ['access_token' => 'encrypted', 'refresh_token' => 'encrypted', 'max_transfer' => 'decimal:2', 'selected_bc_ids' => 'array'];
}
