<?php

namespace App\Modules\Leads\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class WhatsappNumber extends Model
{
    use HasUuids;

    protected $table = 'whatsapp_numbers';

    protected $guarded = [];
}
