<?php

namespace App\Modules\Ads\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class TiktokPixel extends Model
{
    use HasUuids;

    protected $table = 'tiktok_pixels';

    protected $guarded = [];

}
