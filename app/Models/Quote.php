<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Quote extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'customer_id',
        'customer_name',
        'customer_phone',
        'items',
        'valid_until',
        'notes',
    ];

    protected $casts = [
        'items' => 'array',
        'valid_until' => 'date',
    ];

    protected static function booted(): void
    {
        static::saving(function (Quote $quote): void {
            if (! $quote->exists || $quote->isDirty('customer_id')) {
                $customer = Customer::withTrashed()->findOrFail($quote->customer_id);
                $quote->customer_name = $customer->name;
                $quote->customer_phone = $customer->phone;
            }
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function getQuoteNumberAttribute(): string
    {
        return 'P-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    public static function lineTotal(array $item): float
    {
        return round((float) ($item['quantity'] ?? 0) * (float) ($item['unit_price'] ?? 0), 2);
    }

    public function getTotalAttribute(): float
    {
        return round(collect($this->items ?? [])->sum(
            fn (array $item): float => self::lineTotal($item)
        ), 2);
    }
}
