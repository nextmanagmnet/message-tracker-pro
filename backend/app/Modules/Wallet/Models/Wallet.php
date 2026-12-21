<?php

namespace App\Modules\Wallet\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Wallet extends Model
{
    protected $primaryKey = 'client_id';

    public $incrementing = false;

    protected $keyType = 'string';

    // balance is never mass-assigned: only App\Modules\Wallet\Ledger changes it.
    protected $fillable = ['client_id', 'currency'];

    protected $casts = ['balance' => 'decimal:2'];

    protected static function booted(): void
    {
        static::creating(fn (Wallet $w) => $w->reference_code ??= 'W-'.strtoupper(Str::random(6)));
    }

    public static function for(string $clientId): self
    {
        return static::firstOrCreate(['client_id' => $clientId])->refresh();
    }
}
