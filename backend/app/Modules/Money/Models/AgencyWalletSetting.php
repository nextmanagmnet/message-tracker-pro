<?php

namespace App\Modules\Money\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AgencyWalletSetting extends Model
{
    protected $primaryKey = 'agency_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'agency_wallet_settings';

    public $timestamps = false; // created_at / updated_at come from the column defaults

    protected $guarded = [];

    protected $casts = ['commission_percent' => 'decimal:2', 'flat_fee' => 'decimal:2', 'min_topup' => 'decimal:2'];
}
