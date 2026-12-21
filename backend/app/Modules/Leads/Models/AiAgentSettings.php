<?php

namespace App\Modules\Leads\Models;

use Illuminate\Database\Eloquent\Model;

class AiAgentSettings extends Model
{
    protected $table = 'ai_agent_settings';

    protected $primaryKey = 'client_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['enabled' => 'boolean', 'follow_up_enabled' => 'boolean'];
}
