<?php

namespace App\Modules\Money\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AgencyLimit extends Model
{
    protected $primaryKey = 'agency_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'agency_limits';

    public $timestamps = false; // created_at / updated_at come from the column defaults

    protected $guarded = [];

    protected $casts = ['max_daily_transfer' => 'decimal:2', 'payment_approval_over' => 'decimal:2', 'payment_daily_cap' => 'decimal:2'];
}
