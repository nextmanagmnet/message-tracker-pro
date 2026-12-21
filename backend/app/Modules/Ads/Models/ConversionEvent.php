<?php

namespace App\Modules\Ads\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ConversionEvent extends Model
{
    use HasUuids;

    protected $table = 'conversion_events';

    protected $guarded = [];

    const UPDATED_AT = null;

    protected $casts = ['response' => 'array', 'value' => 'float', 'sent_at' => 'datetime'];

}
