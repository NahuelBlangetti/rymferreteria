<?php

namespace App\Models;

use App\Support\PaymentMethods;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Sale extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'user_id',
        'cash_register_id',
        'sale_number',
        'payment_method',
        'subtotal',
        'discount',
        'total',
        'notes',
        'status',
    ];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'discount' => 'decimal:2',
        'total' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::creating(function (Sale $sale) {
            if (empty($sale->sale_number)) {
                // Placeholder único mientras la BD asigna el ID. Se reemplaza en 'created'.
                $sale->sale_number = 'V-TEMP-'.uniqid('', true);
            }
        });

        static::created(function (Sale $sale) {
            // Usa el ID auto-increment como fuente del número: único por definición, sin race condition.
            $sale->updateQuietly([
                'sale_number' => 'V-'.str_pad($sale->id, 6, '0', STR_PAD_LEFT),
            ]);

            if ($sale->payment_method !== PaymentMethods::MIXED && $sale->payments()->doesntExist()) {
                $sale->payments()->create([
                    'cash_register_id' => $sale->cash_register_id,
                    'method' => $sale->payment_method,
                    'amount' => $sale->total,
                ]);
            }
        });

        static::updated(function (Sale $sale) {
            if (! $sale->wasChanged('cash_register_id')) {
                return;
            }

            // Reasignar la caja de la venta mueve también los pagos que estaban en la caja anterior.
            $previous = $sale->getOriginal('cash_register_id');

            $sale->payments()
                ->when(
                    $previous === null,
                    fn ($query) => $query->whereNull('cash_register_id'),
                    fn ($query) => $query->where('cash_register_id', $previous),
                )
                ->update(['cash_register_id' => $sale->cash_register_id]);
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function cashRegister(): BelongsTo
    {
        return $this->belongsTo(CashRegister::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SalePayment::class);
    }

    /**
     * @param  list<array{method: string, amount: float|int|string}>  $parts
     */
    public function storePayments(array $parts): void
    {
        $this->payments()->delete();

        foreach ($parts as $part) {
            $this->payments()->create([
                'cash_register_id' => $this->cash_register_id,
                'method' => $part['method'],
                'amount' => $part['amount'],
            ]);
        }

        $methods = collect($parts)->pluck('method')->unique()->values();

        $this->updateQuietly([
            'payment_method' => $methods->count() > 1
                ? PaymentMethods::MIXED
                : ($methods->first() ?? $this->payment_method),
        ]);
    }

    /**
     * Suma un cobro (monto positivo) o una devolución (monto negativo) a la
     * venta, en la caja donde se movió el dinero. Se acumula sobre el pago del
     * mismo medio y caja si ya existe.
     */
    public function addPayment(string $method, float $amount, ?int $cashRegisterId): void
    {
        $amount = round($amount, 2);

        if (abs($amount) < 0.005) {
            return;
        }

        $payment = $this->payments()
            ->where('method', $method)
            ->when(
                $cashRegisterId === null,
                fn ($query) => $query->whereNull('cash_register_id'),
                fn ($query) => $query->where('cash_register_id', $cashRegisterId),
            )
            ->first();

        if (! $payment) {
            $this->payments()->create([
                'cash_register_id' => $cashRegisterId,
                'method' => $method,
                'amount' => $amount,
            ]);

            return;
        }

        $newAmount = round((float) $payment->amount + $amount, 2);

        if (abs($newAmount) < 0.005) {
            $payment->delete();

            return;
        }

        $payment->update(['amount' => $newAmount]);
    }

    /** Recalcula payment_method según los medios con saldo distinto de cero. */
    public function syncPaymentMethod(): void
    {
        $methods = array_keys($this->paymentTotalsByMethod(fresh: true));

        if ($methods === []) {
            return;
        }

        $this->updateQuietly([
            'payment_method' => count($methods) > 1 ? PaymentMethods::MIXED : $methods[0],
        ]);
    }

    /**
     * Total por medio de pago, sumando todas las cajas (y restando devoluciones).
     *
     * @return array<string, float>
     */
    public function paymentTotalsByMethod(bool $fresh = false): array
    {
        $payments = $this->relationLoaded('payments') && ! $fresh
            ? $this->payments
            : $this->payments()->orderBy('id')->get();

        return $payments
            ->groupBy('method')
            ->map(fn ($group): float => round((float) $group->sum('amount'), 2))
            ->reject(fn (float $amount): bool => abs($amount) < 0.005)
            ->all();
    }

    public function paymentLabel(): string
    {
        return PaymentMethods::label($this->payment_method);
    }

    public function paymentSummary(): string
    {
        $totals = $this->paymentTotalsByMethod();

        if ($totals === []) {
            return $this->paymentLabel();
        }

        if (count($totals) === 1) {
            return PaymentMethods::label(array_key_first($totals));
        }

        return collect($totals)
            ->map(fn (float $amount, string $method) => PaymentMethods::label($method)
                .' '.CashRegister::formatMoney($amount))
            ->implode(' · ');
    }

    public function stockMovements(): MorphMany
    {
        return $this->morphMany(StockMovement::class, 'reference');
    }
}
