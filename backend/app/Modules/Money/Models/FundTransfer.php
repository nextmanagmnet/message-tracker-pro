<?php

namespace App\Modules\Money\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class FundTransfer extends Model
{
    use HasUuids;

    protected $table = 'fund_transfers';

    public $timestamps = false; // created_at / updated_at come from the column defaults

    protected $guarded = [];

    protected $casts = ['amount' => 'decimal:2', 'response' => 'array', 'created_at' => 'datetime'];
}
