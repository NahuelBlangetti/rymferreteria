<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleItem extends Model
{
    protected $fillable = [
        'sale_id',
        'product_id',
        'product_name',
        'sku',
        'barcode',
        'unit',
        'unit_price',
        'quantity',
        'subtotal',
    ];

    protected $casts = [
        'unit_price' => 'decimal:2',
        'quantity' => 'decimal:3',
        'subtotal' => 'decimal:2',
    ];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function isFractional(): bool
    {
        return in_array($this->unit ?: $this->product?->unit, Product::FRACTIONAL_UNITS, true);
    }

    /** Lo que se le reconoce al cliente por devolver esta cantidad, al precio que pagó. */
    public function returnCredit(float $quantity): float
    {
        if (abs($quantity - (float) $this->quantity) < 0.0005) {
            return round((float) $this->subtotal, 2);
        }

        return round($quantity * (float) $this->unit_price, 2);
    }
}
