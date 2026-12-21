<?php

namespace App\Modules\Ads\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class MetaAccount extends Model
{
    use HasUuids;

    protected $table = 'meta_accounts';

    protected $guarded = [];

    protected $hidden = ['capi_token', 'ads_token'];

    protected $casts = ['capi_token' => 'encrypted', 'ads_token' => 'encrypted'];

}
