<?php

namespace App\Modules\Ads\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class TiktokAudience extends Model
{
    use HasUuids;

    protected $table = 'tiktok_audiences';

    protected $guarded = [];

    const UPDATED_AT = null;

}
