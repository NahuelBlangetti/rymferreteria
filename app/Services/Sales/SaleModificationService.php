<?php

namespace App\Services\Sales;

use App\Models\CashRegister;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Support\PaymentMethods;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Modifica una venta ya registrada, típicamente un cambio: el cliente
 * devuelve un producto y se lleva otro. Reintegra el stock de lo que vuelve,
 * descuenta el de lo que se lleva y registra solo la diferencia de dinero
 * (a cobrar o a devolver) en la caja abierta, que puede no ser la original.
 * También cubre agregar productos sin devolver nada, o devolver sin llevar.
 */
class SaleModificationService
{
    /**
     * @param  array<int|string, float|int|string>  $returns  id de la línea de venta => cantidad que vuelve
     * @param  list<array{product_id: int, name: string, unit?: ?string, unit_price: float|int|string, quantity: float|int|string, subtotal: float|int|string}>  $cartItems  lo que se lleva
     * @param  list<array{method: string, amount: float|int|string}>  $paymentParts  la diferencia: montos positivos si se cobra, un solo monto negativo si se devuelve, vacío si no hay diferencia
     */
    public function modify(
        int $saleId,
        array $returns,
        array $cartItems,
        array $paymentParts,
        CashRegister $cashRegister,
        ?int $userId,
        ?string $notes = null,
    ): Sale {
        $returns = array_filter(
            array_map(fn ($quantity): float => round((float) $quantity, 3), $returns),
            fn (float $quantity): bool => $quantity > 0,
        );

        if ($returns === [] && $cartItems === []) {
            throw new RuntimeException('No hay cambios para registrar.');
        }

        return DB::transaction(function () use ($saleId, $returns, $cartItems, $paymentParts, $cashRegister, $userId, $notes): Sale {
            $sale = $this->lockModifiableSale($saleId);
            $items = $sale->items()->lockForUpdate()->get()->keyBy('id');

            $credit = $this->applyReturns($sale, $items, $returns, $userId);

            if ($cartItems === [] && $sale->items()->doesntExist()) {
                throw new RuntimeException('Se devolverían todos los productos. Para eso, cancelá la venta.');
            }

            $added = $this->applyCartItems($sale, $cartItems, $userId);
            $difference = round($added - $credit, 2);

            $this->assertPaymentMatchesDifference($paymentParts, $difference);

            foreach ($paymentParts as $part) {
                $sale->addPayment($part['method'], (float) $part['amount'], $cashRegister->id);
            }

            $sale->subtotal = round((float) $sale->subtotal + $difference, 2);
            $sale->total = round((float) $sale->total + $difference, 2);

            if ((float) $sale->total < 0) {
                throw new RuntimeException('El cambio deja la venta con total negativo. Revisá el descuento de la venta.');
            }

            if (filled($notes)) {
                $sale->notes = filled($sale->notes) ? $sale->notes."\n".$notes : $notes;
            }

            $sale->save();
            $sale->syncPaymentMethod();

            return $sale->fresh(['items', 'payments']);
        });
    }

    /**
     * @param  Collection<int, SaleItem>  $items
     * @param  array<int|string, float>  $returns
     */
    private function applyReturns(Sale $sale, $items, array $returns, ?int $userId): float
    {
        $credit = 0.0;

        foreach ($returns as $itemId => $quantity) {
            /** @var SaleItem|null $item */
            $item = $items->get((int) $itemId);

            if (! $item) {
                throw new RuntimeException('Uno de los productos a devolver ya no forma parte de la venta.');
            }

            $lineQuantity = (float) $item->quantity;

            if ($quantity - $lineQuantity > 0.0005) {
                throw new RuntimeException(
                    "No se puede devolver más de lo vendido de \"{$item->product_name}\" (".Product::formatQuantity($lineQuantity).').'
                );
            }

            $amount = $item->returnCredit($quantity);
            $product = $item->product_id ? Product::lockForUpdate()->find($item->product_id) : null;

            if ($product) {
                $stockBefore = (float) $product->stock;
                $product->increment('stock', $quantity);

                StockMovement::create([
                    'product_id' => $product->id,
                    'user_id' => $userId,
                    'type' => 'in',
                    'quantity' => $quantity,
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockBefore + $quantity,
                    'notes' => "Devolución en la venta {$sale->sale_number}",
                    'reference_type' => Sale::class,
                    'reference_id' => $sale->id,
                ]);
            }

            if (abs($quantity - $lineQuantity) < 0.0005) {
                $item->delete();
            } else {
                $item->update([
                    'quantity' => round($lineQuantity - $quantity, 3),
                    'subtotal' => round((float) $item->subtotal - $amount, 2),
                ]);
            }

            $credit += $amount;
        }

        return round($credit, 2);
    }

    /**
     * @param  list<array<string, mixed>>  $cartItems
     */
    private function applyCartItems(Sale $sale, array $cartItems, ?int $userId): float
    {
        // Las devoluciones ya se aplicaron: si vuelve el mismo producto, su stock cuenta.
        $products = [];

        foreach ($cartItems as $item) {
            $product = Product::lockForUpdate()->find($item['product_id']);

            if (! $product || (float) $product->stock < (float) $item['quantity']) {
                $available = $product ? $product->stock : 0;

                throw new RuntimeException(
                    "Stock insuficiente para \"{$item['name']}\". ".
                    "Disponible: {$available} ".($item['unit'] ?? '').'. '.
                    "En carrito: {$item['quantity']}."
                );
            }

            $products[$item['product_id']] = $product;
        }

        $added = 0.0;

        foreach ($cartItems as $item) {
            $product = $products[$item['product_id']];
            $quantity = round((float) $item['quantity'], 3);
            $unitPrice = round((float) $item['unit_price'], 2);
            $subtotal = round((float) $item['subtotal'], 2);

            // Mismo producto al mismo precio: se suma a la línea existente.
            $line = $sale->items()
                ->where('product_id', $product->id)
                ->where('unit_price', $unitPrice)
                ->lockForUpdate()
                ->first();

            if ($line) {
                $line->update([
                    'quantity' => round((float) $line->quantity + $quantity, 3),
                    'subtotal' => round((float) $line->subtotal + $subtotal, 2),
                ]);
            } else {
                SaleItem::create([
                    'sale_id' => $sale->id,
                    'product_id' => $product->id,
                    'product_name' => $item['name'],
                    'sku' => $product->sku,
                    'barcode' => $product->barcode,
                    'unit' => $item['unit'] ?? $product->unit,
                    'unit_price' => $unitPrice,
                    'quantity' => $quantity,
                    'subtotal' => $subtotal,
                ]);
            }

            $stockBefore = (float) $product->stock;
            $product->decrement('stock', $quantity);

            StockMovement::create([
                'product_id' => $product->id,
                'user_id' => $userId,
                'type' => 'out',
                'quantity' => $quantity,
                'stock_before' => $stockBefore,
                'stock_after' => $stockBefore - $quantity,
                'notes' => "Agregado a la venta {$sale->sale_number}",
                'reference_type' => Sale::class,
                'reference_id' => $sale->id,
            ]);

            $added += $subtotal;
        }

        return round($added, 2);
    }

    /**
     * @param  list<array{method: string, amount: float|int|string}>  $paymentParts
     */
    private function assertPaymentMatchesDifference(array $paymentParts, float $difference): void
    {
        foreach ($paymentParts as $part) {
            if (! in_array($part['method'], PaymentMethods::METHODS, true)) {
                throw new RuntimeException('Medio de pago inválido.');
            }
        }

        $paid = round(collect($paymentParts)->sum(fn (array $part): float => (float) $part['amount']), 2);

        if (abs($paid - $difference) >= 0.01) {
            throw new RuntimeException('El pago no coincide con la diferencia del cambio.');
        }

        if ($difference < 0 && count($paymentParts) !== 1) {
            throw new RuntimeException('La diferencia a devolver tiene que salir de un solo medio de pago.');
        }
    }

    private function lockModifiableSale(int $saleId): Sale
    {
        $sale = Sale::query()->lockForUpdate()->find($saleId);

        if (! $sale) {
            throw new RuntimeException('La venta ya no existe.');
        }

        if ($sale->status !== 'completed') {
            throw new RuntimeException("La venta {$sale->sale_number} está cancelada y no se puede modificar.");
        }

        return $sale;
    }
}
