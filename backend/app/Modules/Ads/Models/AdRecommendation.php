<?php

namespace App\Modules\Ads\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AdRecommendation extends Model
{
    use HasUuids;

    protected $table = 'ad_recommendations';

    protected $guarded = [];

    const UPDATED_AT = null;

    protected $casts = ['action' => 'array', 'result' => 'array'];

}
