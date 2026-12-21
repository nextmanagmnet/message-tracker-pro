<?php

namespace App\Modules\Studio\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

// One generic model for every uuid-keyed studio_* table: StudioRow::t('studio_posts')->where(...).
// Columns are never exposed by name here; controllers whitelist what they accept.
class StudioRow extends Model
{
    use HasUuids;

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = [
        'colors' => 'array', 'fonts' => 'array', 'input' => 'array', 'output' => 'array', 'meta' => 'array', 'content' => 'array',
        'traits' => 'array', 'summary' => 'array', 'audience' => 'array', 'items' => 'array', 'hashtags' => 'array',
        'asset_ids' => 'array', 'reference_asset_ids' => 'array', 'token_encrypted' => 'encrypted',
    ];

    public static function t(string $table): static
    {
        return (new static)->setTable($table);
    }

    /** New row of $table (so create() and friends keep the table). */
    public function newInstance($attributes = [], $exists = false)
    {
        return parent::newInstance($attributes, $exists)->setTable($this->table);
    }
}
