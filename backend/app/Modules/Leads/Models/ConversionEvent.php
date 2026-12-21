<?php

namespace App\Modules\Leads\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ConversionEvent extends Model
{
    use HasUuids;

    protected $table = 'conversion_events';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['response' => 'array', 'value' => 'float'];
}
