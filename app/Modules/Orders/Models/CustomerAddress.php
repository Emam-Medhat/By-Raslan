<?php

namespace App\Modules\Orders\Models;

use App\Modules\Organization\Models\Location;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerAddress extends Model
{
    protected $fillable = ['customer_id', 'label', 'area', 'delivery_area_id', 'address', 'location_id', 'is_default', 'active'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'active' => 'boolean'];
    }

    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function deliveryArea(): BelongsTo { return $this->belongsTo(DeliveryArea::class, 'delivery_area_id'); }
    public function location(): BelongsTo { return $this->belongsTo(Location::class, 'location_id'); }
}
