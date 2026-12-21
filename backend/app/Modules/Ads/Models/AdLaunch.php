<?php

namespace App\Modules\Ads\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AdLaunch extends Model
{
    use HasUuids;

    protected $table = 'ad_launches';

    protected $guarded = [];

    protected $casts = ['params' => 'array', 'tiktok_ad_ids' => 'array'];

}
