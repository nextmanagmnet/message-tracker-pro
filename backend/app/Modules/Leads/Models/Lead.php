<?php

namespace App\Modules\Leads\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Lead extends Model
{
    use HasUuids;

    protected $table = 'leads';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['quality_signals' => 'array', 'is_real' => 'boolean', 'is_repeat_lead' => 'boolean', 'order_value' => 'float', 'message_received_at' => 'datetime', 'stage_updated_at' => 'datetime'];
}
