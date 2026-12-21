<?php

namespace App\Modules\Ads\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class TiktokCampaign extends Model
{
    use HasUuids;

    protected $table = 'tiktok_campaigns';

    protected $guarded = [];

}
