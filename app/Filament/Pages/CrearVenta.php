<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Sales\SaleResource;
use App\Models\CashRegister;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Services\PaymentPriceCalculator;
use App\Services\Sales\SaleModificationService;
use App\Services\Tickets\SaleTicketEscPosBuilder;
use App\Support\PaymentMethods;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

class CrearVenta extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static ?string $navigationLabel = 'Nueva Venta';

    protected static ?string $title = 'Nueva Venta';

    protected static string|\UnitEnum|null $navigationGroup = 'Operaciones';

    protected static ?int $navigationSort = 0;

    protected string $view = 'filament.pages.crear-venta';

    // Búsqueda / escáner unificado
    public string $productQuery = '';

    /** Búsqueda sin coincidencias, para mostrar el aviso después de vaciar el campo. */
    public ?string $missedProductQuery = null;

    public array $searchResults = [];

    // Carrito
    public array $cartItems = [];

    // Pago: uno o más medios. Si hay más de uno, paymentAmounts guarda el monto de cada parte.
    public array $selectedPaymentMethods = [];

    /** @var array<string, float|int|string> */
    public array $paymentAmounts = [];

    public string $notes = '';

    public bool $printTicket = true;

    // Número de venta creada (para confirmación)
    public ?string $lastSaleNumber = null;

    /**
     * Venta ya registrada que se está modificando (cambio de productos: el
     * cliente devuelve algo y/o se lleva otra cosa). Null = venta nueva.
     */
    #[Url(as: 'venta')]
    public ?int $editingSaleId = null;

    /** @var array<int|string, float|int|string> id de línea de la venta => cantidad que vuelve */
    public array $returnQuantities = [];

    public function mount(): void
    {
        if ($this->editingSaleId === null) {
            return;
        }

        $sale = Sale::find($this->editingSaleId);

        if ($sale?->status === 'completed') {
            return;
        }

        $this->editingSaleId = null;

        Notification::make()
            ->title('No se puede modificar esa venta')
            ->body($sale ? 'Solo se pueden modificar ventas completadas.' : 'La venta no existe.')
            ->warning()
            ->send();
    }

    public function getTitle(): string|Htmlable
    {
        $sale = $this->editingSale;

        return $sale ? "Modificar venta {$sale->sale_number}" : static::$title;
    }

    #[Computed]
    public function editingSale(): ?Sale
    {
        return $this->editingSaleId
            ? Sale::with('items.product')->find($this->editingSaleId)
            : null;
    }

    // ── Getters reactivos ──────────────────────────────────────────────

    public function getSubtotal(): float
    {
        return collect($this->cartItems)->sum('subtotal');
    }

    /** Valor de lo que devuelve el cliente, al precio que pagó. */
    public function getReturnCredit(): float
    {
        $credit = 0.0;

        foreach ($this->editingSale?->items ?? [] as $item) {
            $quantity = $this->returnQuantityFor($item);

            if ($quantity > 0) {
                $credit += $item->returnCredit($quantity);
            }
        }

        return round($credit, 2);
    }

    /** Diferencia del cambio: positiva se cobra, negativa se devuelve. */
    public function getAmountDue(): float
    {
        return round($this->getSubtotal() - $this->getReturnCredit(), 2);
    }

    /** Monto que se reparte entre los medios de pago seleccionados. */
    public function getChargeTotal(): float
    {
        return $this->editingSaleId !== null
            ? max($this->getAmountDue(), 0.0)
            : round($this->getSubtotal(), 2);
    }

    public function isRefund(): bool
    {
        return $this->editingSaleId !== null && $this->getAmountDue() <= -0.01;
    }

    public function hasPendingChanges(): bool
    {
        if ($this->cartItems !== []) {
            return true;
        }

        foreach ($this->editingSale?->items ?? [] as $item) {
            if ($this->returnQuantityFor($item) > 0) {
                return true;
            }
        }

        return false;
    }

    public function canConfirm(): bool
    {
        if ($this->editingSaleId === null) {
            return $this->paymentCoversTotal();
        }

        if (! $this->hasPendingChanges()) {
            return false;
        }

        $due = $this->getAmountDue();

        if (abs($due) < 0.01) {
            return true;
        }

        return $due < 0
            ? count($this->selectedPaymentMethods) === 1
            : $this->paymentCoversTotal();
    }

    public function returnQuantityFor(SaleItem $item): float
    {
        $quantity = (float) str_replace(',', '.', (string) ($this->returnQuantities[$item->id] ?? 0));

        return max(0.0, min($quantity, (float) $item->quantity));
    }

    public function updatedReturnQuantities(mixed $value, string $key): void
    {
        $item = $this->editingSale?->items->firstWhere('id', (int) $key);

        if (! $item) {
            unset($this->returnQuantities[$key]);

            return;
        }

        $quantity = round((float) str_replace(',', '.', (string) $value), 3);
        $quantity = $item->isFractional() ? $quantity : (float) (int) $quantity;
        $this->returnQuantities[$key] = max(0.0, min($quantity, (float) $item->quantity));

        $this->keepSingleRefundMethod();
        $this->redistributePaymentAmounts();
    }

    public function returnWholeLine(int $itemId): void
    {
        $item = $this->editingSale?->items->firstWhere('id', $itemId);

        if (! $item) {
            return;
        }

        $this->returnQuantities[$itemId] = (float) $item->quantity;
        $this->keepSingleRefundMethod();
        $this->redistributePaymentAmounts();
    }

    /** La diferencia a devolver sale de un solo medio. */
    private function keepSingleRefundMethod(): void
    {
        if ($this->isRefund() && count($this->selectedPaymentMethods) > 1) {
            $this->selectedPaymentMethods = [$this->selectedPaymentMethods[0]];
            $this->repriceCart();
        }
    }

    public function getCartCount(): float
    {
        return collect($this->cartItems)->sum('quantity');
    }

    #[Computed]
    public function hasCashRegisterOpen(): bool
    {
        return CashRegister::where('status', 'open')->exists();
    }

    // ── Búsqueda / escáner unificado ───────────────────────────────────

    public function updatedProductQuery(): void
    {
        $query = trim($this->productQuery);

        if ($query === '') {
            $this->searchResults = [];

            return;
        }

        // Un debounce atrasado puede reenviar el código que ya se descartó.
        if ($this->missedProductQuery !== null && $query === $this->missedProductQuery) {
            $this->productQuery = '';
            $this->searchResults = [];

            return;
        }

        $this->missedProductQuery = null;

        if (strlen($query) < 2) {
            $this->searchResults = [];

            return;
        }

        $this->searchResults = $this->findProducts($query);
    }

    public function addProduct(?string $query = null): void
    {
        $query = trim($query ?? $this->productQuery);

        if ($query === '') {
            return;
        }

        $exact = Product::where('active', true)
            ->where(fn ($q) => $q->where('barcode', $query)->orWhere('sku', $query))
            ->first();

        if ($exact) {
            $this->resetProductSearch($query);
            $this->addToCart($exact->id);
            $this->dispatch('focus-product-search');

            return;
        }

        $this->searchResults = strlen($query) >= 2 ? $this->findProducts($query) : [];

        if (count($this->searchResults) === 1) {
            $productId = $this->searchResults[0]['id'];
            $this->resetProductSearch($query);
            $this->addToCart($productId);
            $this->dispatch('focus-product-search');

            return;
        }

        if (count($this->searchResults) > 1) {
            $this->productQuery = $query;
            $this->missedProductQuery = null;

            Notification::make()
                ->title('Producto no encontrado')
                ->body('Hay varios resultados. Seleccioná uno de la lista.')
                ->warning()
                ->send();

            return;
        }

        $this->resetProductSearch($query);
        $this->missedProductQuery = $query;
        $this->dispatch('focus-product-search');

        Notification::make()
            ->title('Producto no encontrado')
            ->body("No hay productos para \"{$query}\".")
            ->warning()
            ->send();
    }

    private function findProducts(string $query): array
    {
        return Product::where('active', true)
            ->where(fn ($q) => $q
                ->where('name', 'like', "%{$query}%")
                ->orWhere('sku', 'like', "%{$query}%")
                ->orWhere('barcode', 'like', "%{$query}%")
            )
            ->orderBy('name')
            ->limit(8)
            ->get(['id', 'name', 'sale_price', 'stock', 'unit', 'sku', 'barcode', 'image'])
            ->map(function (Product $product): array {
                $row = $product->only(['id', 'name', 'sale_price', 'stock', 'unit', 'sku', 'barcode']);
                $row['sale_price'] = $this->priceForCart((float) $product->sale_price);
                $row['image_url'] = filled($product->image)
                    ? Storage::disk('public')->url($product->image)
                    : null;

                return $row;
            })
            ->values()
            ->all();
    }

    private function resetProductSearch(?string $submittedQuery = null): void
    {
        $query = $submittedQuery ?? $this->productQuery;
        $this->productQuery = '';
        $this->searchResults = [];
        $this->missedProductQuery = null;
        $this->dispatch('clear-product-search', query: $query);
    }

    // ── Carrito ────────────────────────────────────────────────────────

    public function addToCart(int $productId): void
    {
        $product = Product::find($productId);

        if (! $product) {
            return;
        }

        $existingIndex = collect($this->cartItems)
            ->search(fn ($item) => $item['product_id'] === $productId);

        if ($product->sale_price <= 0) {
            Notification::make()
                ->title("Precio en $0: {$product->name}")
                ->body('Este producto no tiene precio de venta cargado. Verificá el producto antes de vender.')
                ->warning()
                ->persistent()
                ->send();
        }

        if ($existingIndex !== false) {
            if ($product->isFractional()) {
                Notification::make()
                    ->title("{$product->name} ya está en el carrito")
                    ->body("Editá la cantidad en {$product->unit} directamente en el carrito.")
                    ->warning()
                    ->send();

                return;
            }

            $newQty = $this->cartItems[$existingIndex]['quantity'] + 1;
            $availableStock = $this->cartItems[$existingIndex]['stock'];

            if ($newQty > $availableStock) {
                Notification::make()
                    ->title("Stock insuficiente: {$product->name}")
                    ->body("Solo hay {$availableStock} {$product->unit} disponibles.")
                    ->warning()
                    ->send();

                return;
            }

            $this->cartItems[$existingIndex]['quantity'] = $newQty;
            $this->cartItems[$existingIndex]['subtotal'] = $newQty * $this->cartItems[$existingIndex]['unit_price'];
        } else {
            if ($product->stock <= 0) {
                Notification::make()
                    ->title("Sin stock: {$product->name}")
                    ->body('Este producto no tiene unidades disponibles.')
                    ->warning()
                    ->send();

                return;
            }

            $basePrice = (float) $product->sale_price;
            $unitPrice = $this->priceForCart($basePrice);

            $this->cartItems[] = [
                'product_id' => $product->id,
                'name' => $product->name,
                'unit' => $product->unit,
                'is_fractional' => $product->isFractional(),
                'base_price' => $basePrice,
                'unit_price' => $unitPrice,
                'quantity' => 1,
                'subtotal' => $unitPrice,
                'stock' => (float) $product->stock,
            ];
        }

        $this->resetProductSearch();
        $this->dispatch('focus-product-search');

        Notification::make()
            ->title("{$product->name} agregado")
            ->success()
            ->duration(1500)
            ->send();
    }

    public function removeFromCart(int $index): void
    {
        unset($this->cartItems[$index]);
        $this->cartItems = array_values($this->cartItems);
    }

    public function updateQuantity(int $index, mixed $quantity): void
    {
        $isFractional = $this->cartItems[$index]['is_fractional'] ?? false;
        $qty = round((float) str_replace(',', '.', (string) $quantity), 3);
        $qty = $isFractional ? $qty : (float) (int) $qty;

        if ($qty <= 0) {
            $this->removeFromCart($index);

            return;
        }

        $availableStock = $this->cartItems[$index]['stock'];

        if ($qty > $availableStock) {
            Notification::make()
                ->title('Stock insuficiente')
                ->body("Solo hay {$availableStock} {$this->cartItems[$index]['unit']} disponibles.")
                ->warning()
                ->send();

            return;
        }

        $this->cartItems[$index]['quantity'] = $qty;
        $this->cartItems[$index]['subtotal'] = $qty * $this->cartItems[$index]['unit_price'];
    }

    public function clearCart(): void
    {
        $this->cartItems = [];
        $this->resetPayment();
        $this->notes = '';
        $this->lastSaleNumber = null;
    }

    public function togglePaymentMethod(string $method): void
    {
        if (! in_array($method, PaymentMethods::METHODS, true)) {
            return;
        }

        if (in_array($method, $this->selectedPaymentMethods, true)) {
            $this->selectedPaymentMethods = array_values(array_filter(
                $this->selectedPaymentMethods,
                fn (string $selected): bool => $selected !== $method
            ));
            unset($this->paymentAmounts[$method]);
        } elseif ($this->isRefund()) {
            // Devolución de la diferencia: un solo medio, se reemplaza el elegido.
            $this->selectedPaymentMethods = [$method];
        } else {
            $this->selectedPaymentMethods[] = $method;
        }

        $this->repriceCart();
        $this->redistributePaymentAmounts();

        $query = trim($this->productQuery);
        if (strlen($query) >= 2) {
            $this->searchResults = $this->findProducts($query);
        }
    }

    public function splitPaymentEqually(): void
    {
        $this->redistributePaymentAmounts();
    }

    public function updatedPaymentAmounts(mixed $value, string $key): void
    {
        if (count($this->selectedPaymentMethods) !== 2) {
            return;
        }

        $other = collect($this->selectedPaymentMethods)
            ->first(fn (string $method): bool => $method !== $key);

        if ($other === null) {
            return;
        }

        $this->paymentAmounts[$other] = round($this->getChargeTotal() - (float) str_replace(',', '.', (string) $value), 2);
    }

    public function isPaymentMethodSelected(string $method): bool
    {
        return in_array($method, $this->selectedPaymentMethods, true);
    }

    public function getPaymentPartsTotal(): float
    {
        return round(collect($this->selectedPaymentMethods)
            ->sum(fn (string $method): float => (float) ($this->paymentAmounts[$method] ?? 0)), 2);
    }

    public function paymentCoversTotal(): bool
    {
        if ($this->selectedPaymentMethods === []) {
            return false;
        }

        if (count($this->selectedPaymentMethods) === 1) {
            return true;
        }

        foreach ($this->selectedPaymentMethods as $method) {
            if ((float) ($this->paymentAmounts[$method] ?? 0) <= 0) {
                return false;
            }
        }

        return abs($this->getPaymentPartsTotal() - $this->getChargeTotal()) < 0.01;
    }

    /**
     * @return list<array{method: string, amount: float}>
     */
    public function resolvedPaymentParts(): array
    {
        $total = $this->getChargeTotal();

        if (count($this->selectedPaymentMethods) === 1) {
            return [[
                'method' => $this->selectedPaymentMethods[0],
                'amount' => $total,
            ]];
        }

        $parts = [];

        foreach ($this->selectedPaymentMethods as $method) {
            $parts[] = [
                'method' => $method,
                'amount' => round((float) ($this->paymentAmounts[$method] ?? 0), 2),
            ];
        }

        return $parts;
    }

    private function resetPayment(): void
    {
        $this->selectedPaymentMethods = [];
        $this->paymentAmounts = [];
    }

    private function priceForCart(float $basePrice): float
    {
        return app(PaymentPriceCalculator::class)
            ->applyForMethods($basePrice, $this->selectedPaymentMethods);
    }

    private function repriceCart(): void
    {
        foreach ($this->cartItems as $index => $item) {
            $basePrice = (float) ($item['base_price'] ?? $item['unit_price']);
            $unitPrice = $this->priceForCart($basePrice);

            $this->cartItems[$index]['base_price'] = $basePrice;
            $this->cartItems[$index]['unit_price'] = $unitPrice;
            $this->cartItems[$index]['subtotal'] = $unitPrice * (float) $item['quantity'];
        }
    }

    private function redistributePaymentAmounts(): void
    {
        $methods = $this->selectedPaymentMethods;
        $count = count($methods);
        $this->paymentAmounts = array_intersect_key($this->paymentAmounts, array_flip($methods));

        if ($count === 0) {
            return;
        }

        $total = $this->getChargeTotal();

        if ($count === 1) {
            $this->paymentAmounts[$methods[0]] = $total;

            return;
        }

        $share = round($total / $count, 2);
        $assigned = 0.0;

        foreach ($methods as $index => $method) {
            if ($index === $count - 1) {
                $this->paymentAmounts[$method] = round($total - $assigned, 2);
            } else {
                $this->paymentAmounts[$method] = $share;
                $assigned += $share;
            }
        }
    }

    // ── Confirmar venta ───────────────────────────────────────────────

    public function confirmSale(): void
    {
        if ($this->editingSaleId !== null) {
            $this->confirmSaleModification();

            return;
        }

        if (empty($this->cartItems)) {
            Notification::make()->title('El carrito está vacío')->warning()->send();

            return;
        }

        if ($this->selectedPaymentMethods === []) {
            Notification::make()->title('Seleccioná un método de pago')->warning()->send();

            return;
        }

        if (! $this->paymentCoversTotal()) {
            Notification::make()
                ->title('El pago mixto no cubre el total')
                ->body('La suma de las partes tiene que ser igual al total de la venta.')
                ->warning()
                ->send();

            return;
        }

        $paymentParts = $this->resolvedPaymentParts();
        $paymentMethod = count($paymentParts) > 1
            ? PaymentMethods::MIXED
            : $paymentParts[0]['method'];

        $cashRegister = CashRegister::where('status', 'open')->first();

        if (! $cashRegister) {
            Notification::make()
                ->title('No hay caja abierta')
                ->body('Debés abrir una caja antes de registrar una venta.')
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        $sale = null;

        try {
            DB::transaction(function () use ($cashRegister, $paymentMethod, $paymentParts, &$sale) {
                // Lock all products upfront and validate stock before crear nada
                $products = [];

                foreach ($this->cartItems as $item) {
                    $product = Product::lockForUpdate()->find($item['product_id']);

                    if (! $product || $product->stock < $item['quantity']) {
                        $available = $product ? $product->stock : 0;

                        throw new \RuntimeException(
                            "Stock insuficiente para \"{$item['name']}\". ".
                            "Disponible: {$available} {$item['unit']}. ".
                            "En carrito: {$item['quantity']}."
                        );
                    }

                    $products[$item['product_id']] = $product;
                }

                $subtotal = $this->getSubtotal();

                $sale = Sale::create([
                    'user_id' => Auth::id(),
                    'cash_register_id' => $cashRegister->id,
                    'payment_method' => $paymentMethod,
                    'subtotal' => $subtotal,
                    'discount' => 0,
                    'total' => $subtotal,
                    'notes' => $this->notes,
                    'status' => 'completed',
                ]);

                foreach ($this->cartItems as $item) {
                    $product = $products[$item['product_id']];

                    SaleItem::create([
                        'sale_id' => $sale->id,
                        'product_id' => $item['product_id'],
                        'product_name' => $item['name'],
                        'sku' => $product->sku,
                        'barcode' => $product->barcode,
                        'unit' => $item['unit'] ?? $product->unit,
                        'unit_price' => $item['unit_price'],
                        'quantity' => $item['quantity'],
                        'subtotal' => $item['subtotal'],
                    ]);

                    $stockBefore = $product->stock;
                    $product->decrement('stock', $item['quantity']);

                    StockMovement::create([
                        'product_id' => $product->id,
                        'user_id' => Auth::id(),
                        'type' => 'out',
                        'quantity' => $item['quantity'],
                        'stock_before' => $stockBefore,
                        'stock_after' => $stockBefore - $item['quantity'],
                        'notes' => "Venta {$sale->sale_number}",
                        'reference_type' => Sale::class,
                        'reference_id' => $sale->id,
                    ]);
                }

                $sale->storePayments($paymentParts);

                $this->lastSaleNumber = $sale->sale_number;
            });
        } catch (\RuntimeException $e) {
            Notification::make()
                ->title('No se pudo registrar la venta')
                ->body($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->cartItems = [];
        $this->resetPayment();
        $this->notes = '';

        if ($this->printTicket) {
            $ticket = app(SaleTicketEscPosBuilder::class)->build($sale);
            $this->dispatch('print-escpos-ticket', content: $ticket);
        }

        Notification::make()
            ->title("¡Venta {$this->lastSaleNumber} registrada!")
            ->body('El stock fue actualizado automáticamente.')
            ->success()
            ->persistent()
            ->send();
    }

    /**
     * Cambio sobre una venta existente: reintegra lo que vuelve, descuenta lo
     * que se lleva y cobra o devuelve solo la diferencia.
     */
    private function confirmSaleModification(): void
    {
        if (! $this->hasPendingChanges()) {
            Notification::make()
                ->title('No hay cambios para registrar')
                ->body('Indicá qué devuelve el cliente y/o escaneá lo que se lleva.')
                ->warning()
                ->send();

            return;
        }

        $due = $this->getAmountDue();

        if ($due >= 0.01) {
            if ($this->selectedPaymentMethods === []) {
                Notification::make()->title('Seleccioná cómo paga la diferencia')->warning()->send();

                return;
            }

            if (! $this->paymentCoversTotal()) {
                Notification::make()
                    ->title('El pago mixto no cubre la diferencia')
                    ->body('La suma de las partes tiene que ser igual a la diferencia a cobrar.')
                    ->warning()
                    ->send();

                return;
            }

            $paymentParts = $this->resolvedPaymentParts();
        } elseif ($due <= -0.01) {
            if (count($this->selectedPaymentMethods) !== 1) {
                Notification::make()->title('Seleccioná cómo le devolvés la diferencia')->warning()->send();

                return;
            }

            $paymentParts = [['method' => $this->selectedPaymentMethods[0], 'amount' => $due]];
        } else {
            $paymentParts = [];
        }

        $cashRegister = CashRegister::where('status', 'open')->first();

        if (! $cashRegister) {
            Notification::make()
                ->title('No hay caja abierta')
                ->body('Abrí una caja antes de modificar una venta.')
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        $returns = [];

        foreach ($this->editingSale->items as $item) {
            $quantity = $this->returnQuantityFor($item);

            if ($quantity > 0) {
                $returns[$item->id] = $quantity;
            }
        }

        try {
            $sale = app(SaleModificationService::class)->modify(
                $this->editingSaleId,
                $returns,
                $this->cartItems,
                $paymentParts,
                $cashRegister,
                Auth::id(),
                trim($this->notes) ?: null,
            );
        } catch (\RuntimeException $e) {
            Notification::make()
                ->title('No se pudo modificar la venta')
                ->body($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->cartItems = [];
        $this->returnQuantities = [];
        $this->resetPayment();
        $this->notes = '';
        $this->lastSaleNumber = null;
        // Vuelve al modo venta nueva (y saca ?venta= de la URL) para que la
        // próxima compra no se sume por error a esta venta.
        $this->editingSaleId = null;
        unset($this->editingSale);

        if ($this->printTicket) {
            $ticket = app(SaleTicketEscPosBuilder::class)->build($sale);
            $this->dispatch('print-escpos-ticket', content: $ticket);
        }

        $settlement = match (true) {
            $due >= 0.01 => 'Se cobraron '.CashRegister::formatMoney($due).' de diferencia.',
            $due <= -0.01 => 'Se devolvieron '.CashRegister::formatMoney(abs($due)).' de diferencia.',
            default => 'Cambio sin diferencia de precio.',
        };

        Notification::make()
            ->title("Venta {$sale->sale_number} modificada")
            ->body($settlement.' Nuevo total: '.CashRegister::formatMoney((float) $sale->total).'. El stock fue actualizado.')
            ->success()
            ->persistent()
            ->actions([
                Action::make('viewSale')
                    ->label('Ver venta')
                    ->url(SaleResource::getUrl('edit', ['record' => $sale])),
            ])
            ->send();
    }
}
