<?php

namespace App\Modules\Leads\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Conversation extends Model
{
    use HasUuids;

    protected $table = 'conversations';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['last_inbound_at' => 'datetime', 'last_outbound_at' => 'datetime', 'last_message_at' => 'datetime', 'analyzed_at' => 'datetime', 'last_follow_up_at' => 'datetime'];
}
