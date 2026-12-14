<?php

namespace App\Modules\Orders\Models;

use App\Modules\Organization\Models\Location;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryArea extends Model
{
    protected $fillable = ['name', 'name_norm', 'location_id', 'delivery_fee', 'active', 'sort', 'notes'];

    protected function casts(): array
    {
        return [
            'delivery_fee' => 'decimal:2',
            'active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    public static function norm(string $name): string
    {
        $n = preg_replace('/\s+/u', ' ', trim(mb_strtolower($name)));
        return $n ?? trim(mb_strtolower($name));
    }

    public function scopeActive($q)
    {
        return $q->where('active', true);
    }
}
