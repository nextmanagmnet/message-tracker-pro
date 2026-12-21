<?php

namespace App\Modules\Ads\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AdMedia extends Model
{
    use HasUuids;

    protected $table = 'ad_media';

    protected $guarded = [];

    const UPDATED_AT = null;

}
