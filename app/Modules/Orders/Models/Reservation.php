<?php

namespace App\Modules\Orders\Models;

use App\Modules\Organization\Models\Location;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Reservation extends Model
{
    public const STATUSES = ['pending', 'confirmed', 'converted', 'cancelled'];

    protected $fillable = [
        'no', 'customer_id', 'address_id', 'location_id', 'delivery_area_id', 'area',
        'reservation_date', 'scheduled_for', 'status',
        'customer_name', 'customer_phone', 'customer_address',
        'delivery_fee', 'pay_method', 'note', 'notes',
        'created_by', 'confirmed_by', 'confirmed_at',
        'converted_order_id', 'online_order_id', 'converted_at',
    ];

    protected function casts(): array
    {
        return [
            'reservation_date' => 'date',
            'scheduled_for' => 'date',
            'delivery_fee' => 'decimal:2',
            'confirmed_at' => 'datetime',
            'converted_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function location(): BelongsTo { return $this->belongsTo(Location::class, 'location_id'); }
    public function deliveryArea(): BelongsTo { return $this->belongsTo(DeliveryArea::class, 'delivery_area_id'); }
    public function convertedOrder(): BelongsTo { return $this->belongsTo(OnlineOrder::class, 'converted_order_id'); }
    public function onlineOrder(): BelongsTo { return $this->belongsTo(OnlineOrder::class, 'online_order_id'); }
    public function lines(): HasMany { return $this->hasMany(ReservationLine::class, 'reservation_id'); }

    public function getDateAttribute(): ?string
    {
        $d = $this->reservation_date ?? $this->scheduled_for;
        return $d?->toDateString();
    }
}
