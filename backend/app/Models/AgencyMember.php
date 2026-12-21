<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AgencyMember extends Model
{
    use HasUuids;

    protected $fillable = ['agency_id', 'user_id', 'role', 'client_id', 'permissions'];

    protected function casts(): array
    {
        return ['permissions' => 'array'];
    }
}
