<?php

namespace App\Modules\Wallet\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class WhishPayment extends Model
{
    use HasUuids;

    protected $primaryKey = 'external_id';

    protected $fillable = ['client_id', 'amount', 'currency', 'created_by'];

    protected $casts = ['amount' => 'decimal:2', 'settled_at' => 'datetime'];
}
