<?php

namespace App\Modules\Ads\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Lead extends Model
{
    use HasUuids;

    protected $table = 'leads';

    protected $guarded = [];

    const UPDATED_AT = null;

}
