<?php

namespace App\Modules\Ads\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    use HasUuids;

    protected $table = 'products';

    protected $guarded = [];

    const UPDATED_AT = null;

    protected $casts = ['images' => 'array', 'videos' => 'array'];

}
