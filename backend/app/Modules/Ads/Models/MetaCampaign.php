<?php

namespace App\Modules\Ads\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class MetaCampaign extends Model
{
    use HasUuids;

    protected $table = 'meta_campaigns';

    protected $guarded = [];

    const CREATED_AT = null;

}
