<?php

namespace App\Modules\Money\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class TopupRequest extends Model
{
    use HasUuids;

    protected $table = 'topup_requests';

    public $timestamps = false; // created_at / updated_at come from the column defaults

    protected $guarded = [];

    protected $casts = ['amount' => 'decimal:2', 'fee' => 'decimal:2', 'created_at' => 'datetime'];
}
