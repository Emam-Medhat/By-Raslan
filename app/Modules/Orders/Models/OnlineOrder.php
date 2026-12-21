<?php

namespace App\Modules\Orders\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OnlineOrder extends Model
{
    public const STATUSES = ['new','accepted','preparing','ready','out','delivered','cancelled'];

    public const STATUS_LABELS = [
        'new' => 'جديد',
        'accepted' => 'مقبول',
        'preparing' => 'قيد التحضير',
        'ready' => 'جاهز',
        'out' => 'في الطريق',
        'delivered' => 'تم التوصيل',
        'cancelled' => 'ملغي',
    ];

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status ?? 'new'] ?? $this->status;
    }

    protected $fillable = [
        'no', 'token', 'customer_id', 'address_id', 'delivery_area_id', 'area', 'location_id',
        'channel', 'from_app', 'status', 'address', 'note', 'pay_method', 'est_total',
        'subtotal', 'delivery_fee', 'total', 'paid', 'driver', 'driver_id', 'cancel_reason',
        'handled_by', 'accepted_at', 'ready_at', 'out_at', 'delivered_at',
        'collection_method', 'collected_amount', 'collected_by', 'collected_at', 'sale_id', 'reservation_id',
    ];

    protected function casts(): array
    {
        return [
            'from_app' => 'boolean',
            'est_total' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'delivery_fee' => 'decimal:2',
            'total' => 'decimal:2',
            'paid' => 'boolean',
            'accepted_at' => 'datetime',
            'ready_at' => 'datetime',
            'out_at' => 'datetime',
            'delivered_at' => 'datetime',
            'collected_amount' => 'decimal:2',
            'collected_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function location(): BelongsTo { return $this->belongsTo(\App\Modules\Organization\Models\Location::class, 'location_id'); }
    public function deliveryArea(): BelongsTo { return $this->belongsTo(DeliveryArea::class, 'delivery_area_id'); }
    public function driverRecord(): BelongsTo { return $this->belongsTo(Driver::class, 'driver_id'); }
    public function reservation(): BelongsTo { return $this->belongsTo(Reservation::class, 'reservation_id'); }
    public function lines(): HasMany { return $this->hasMany(OnlineOrderLine::class, 'order_id')->orderBy('line'); }
    public function boxes(): HasMany { return $this->hasMany(OnlineOrderBox::class, 'order_id')->where('removed', false); }
    public function driverName(): ?string { return $this->driverRecord?->name ?? $this->driver; }
}
