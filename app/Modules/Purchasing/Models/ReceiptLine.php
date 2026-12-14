<?php

namespace App\Modules\Purchasing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReceiptLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['receipt_id', 'line', 'item_id', 'weighed', 'rejected', 'accepted', 'price', 'temp', 'expires', 'spec_version', 'lot_code', 'note'];

    protected function casts(): array
    {
        return [
            'weighed' => 'decimal:3',
            'rejected' => 'decimal:3',
            'accepted' => 'decimal:3',
            'price' => 'decimal:2',
            'expires' => 'date',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Catalog\Models\Item::class);
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }
}