<?php

namespace App\Modules\Catalog\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Family extends Model
{
    protected $fillable = ['name', 'arm', 'parent_id', 'tag'];

    public function items(): HasMany
    {
        return $this->hasMany(Item::class);
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}