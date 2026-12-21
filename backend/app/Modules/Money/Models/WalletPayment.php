<?php

namespace App\Modules\Money\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class WalletPayment extends Model
{
    use HasUuids;

    protected $table = 'wallet_payments';

    public $timestamps = false; // created_at / updated_at come from the column defaults

    protected $guarded = [];

    protected $casts = ['amount' => 'decimal:2', 'created_at' => 'datetime'];
}
