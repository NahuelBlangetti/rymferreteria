<?php

namespace App\Filament\Pages;

use App\Filament\Resources\CashRegisters\CashRegisterResource;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Sales\SaleResource;
use App\Models\CashRegister;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Support\PaymentMethods;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;

class Dashboard extends BaseDashboard
{
    protected static ?string $navigationLabel = 'Inicio';

    protected static ?string $title = 'Inicio';

    protected string $view = 'filament.pages.dashboard';

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getHeading(): string|Htmlable|null
    {
        return null;
    }

    /**
     * El tablero se dibuja en la vista propia.
     *
     * @return array<int, never>
     */
    public function getWidgets(): array
    {
        return [];
    }

    /**
     * @return array<string>
     */
    public function getPageClasses(): array
    {
        return ['bp-dashboard-page'];
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function board(): array
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return ['ready' => false];
        }

        $now = now();
        $register = CashRegister::query()
            ->with('user')
            ->where('status', 'open')
            ->latest('opened_at')
            ->first();

        $since = $now->copy()->startOfDay()->subDays(13);
        $recentSales = Sale::query()
            ->where('status', 'completed')
            ->where('created_at', '>=', $since)
            ->get(['id', 'total', 'created_at', 'payment_method']);

        $byDay = $recentSales->groupBy(fn (Sale $sale) => $sale->created_at->toDateString());
        $todayKey = $now->toDateString();
        $yesterdayKey = $now->copy()->subDay()->toDateString();
        $todaySales = $byDay->get($todayKey, collect());
        $yesterdaySales = $byDay->get($yesterdayKey, collect());

        $todayCount = $todaySales->count();
        $yesterdayCount = $yesterdaySales->count();
        $todayTotal = (float) $todaySales->sum('total');
        $delta = $yesterdayCount > 0
            ? (int) round((($todayCount - $yesterdayCount) / $yesterdayCount) * 100)
            : ($todayCount > 0 ? 100 : 0);

        $monthTotal = (float) Sale::query()
            ->where('status', 'completed')
            ->where('created_at', '>=', $now->copy()->startOfMonth())
            ->sum('total');

        $lowStock = Product::query()
            ->where('active', true)
            ->whereColumn('stock', '<=', 'min_stock')
            ->where('min_stock', '>', 0)
            ->count();

        $activeProducts = Product::query()->where('active', true)->count();

        $chartMax = 0.0;
        $chart = [];

        for ($i = 0; $i < 14; $i++) {
            $date = $since->copy()->addDays($i);
            $total = (float) $byDay->get($date->toDateString(), collect())->sum('total');
            $chartMax = max($chartMax, $total);
            $chart[] = [
                'number' => $date->format('d'),
                'weekday' => $date->locale('es')->isoFormat('dd'),
                'total' => $total,
                'money' => $this->money($total),
                'isToday' => $date->isToday(),
            ];
        }

        foreach ($chart as $index => $day) {
            $chart[$index]['height'] = $chartMax > 0
                ? max(8, (int) round(($day['total'] / $chartMax) * 100))
                : 8;
        }

        return [
            'ready' => true,
            'storeName' => (string) config('store.name'),
            'greeting' => match (true) {
                $now->hour < 12 => 'Buen día',
                $now->hour < 19 => 'Buenas tardes',
                default => 'Buenas noches',
            },
            'name' => str($user->name)->before(' ')->toString(),
            'dateLabel' => $now->locale('es')->isoFormat('dddd D [de] MMMM'),
            'tagline' => (string) config('store.tagline'),
            'address' => (string) config('store.address'),
            'register' => $this->registerCard($register),
            'delta' => $delta,
            'stats' => [
                [
                    'label' => 'Ventas hoy',
                    'value' => (string) $todayCount,
                    'hint' => ($delta > 0 ? '+' : '').$delta.'% vs ayer',
                    'tone' => $delta > 0 ? 'ok' : ($delta < 0 ? 'warn' : 'flat'),
                    'url' => SaleResource::getUrl('index'),
                ],
                [
                    'label' => 'Ingresos hoy',
                    'value' => $this->money($todayTotal),
                    'hint' => 'Mes '.$this->money($monthTotal),
                    'tone' => 'pink',
                    'url' => SaleResource::getUrl('index'),
                ],
                [
                    'label' => 'Ticket promedio',
                    'value' => $this->money($todayCount > 0 ? $todayTotal / $todayCount : 0),
                    'hint' => $todayCount === 1 ? '1 venta hoy' : $todayCount.' ventas hoy',
                    'tone' => 'cyan',
                    'url' => ReporteMensual::getUrl(),
                ],
                [
                    'label' => 'Para reponer',
                    'value' => (string) $lowStock,
                    'hint' => $lowStock > 0 ? 'de '.$activeProducts.' activos' : 'stock en orden',
                    'tone' => $lowStock > 0 ? 'warn' : 'ok',
                    'url' => ProductResource::getUrl('index'),
                ],
            ],
            'chart' => $chart,
            'chartQuiet' => $chartMax <= 0,
            'payments' => $this->paymentRows($todaySales),
            'sales' => $this->latestSales(),
            'products' => $this->topProducts(),
            'stock' => $this->stockRows(),
            'links' => [
                'sale' => CrearVenta::getUrl(),
                'sales' => SaleResource::getUrl('index'),
                'products' => ProductResource::getUrl('index'),
                'report' => ReporteMensual::getUrl(),
            ],
        ];
    }

    /**
     * @return array{open: bool, status: string, detail: string, money: ?string, url: string}
     */
    private function registerCard(?CashRegister $register): array
    {
        if ($register === null) {
            return [
                'open' => false,
                'status' => 'Cerrada',
                'detail' => 'Sin turno activo',
                'money' => null,
                'url' => CashRegisterResource::getUrl('create'),
            ];
        }

        $openedAt = $register->opened_at?->format('H:i');
        $cashier = $register->user?->name ?? 'Turno en curso';

        return [
            'open' => true,
            'status' => 'Abierta',
            'detail' => $openedAt ? $cashier.' · desde '.$openedAt : $cashier,
            'money' => $this->money($register->calculateExpectedAmount(), true),
            'url' => CashRegisterResource::getUrl('edit', ['record' => $register]),
        ];
    }

    /**
     * @param  Collection<int, Sale>  $sales
     * @return list<array{key: string, label: string, money: string, share: float}>
     */
    private function paymentRows(Collection $sales): array
    {
        $ids = $sales->pluck('id')->all();
        $loaded = $ids === []
            ? collect()
            : Sale::query()->with('payments')->whereIn('id', $ids)->get();

        $totals = [
            PaymentMethods::CASH => 0.0,
            PaymentMethods::TRANSFER => 0.0,
            PaymentMethods::DEBIT => 0.0,
            PaymentMethods::CREDIT => 0.0,
            PaymentMethods::CARD => 0.0,
        ];

        foreach ($loaded as $sale) {
            if ($sale->payment_method === PaymentMethods::MIXED && $sale->payments->isNotEmpty()) {
                foreach ($sale->payments as $payment) {
                    if (array_key_exists($payment->method, $totals)) {
                        $totals[$payment->method] += (float) $payment->amount;
                    }
                }

                continue;
            }

            if (array_key_exists($sale->payment_method, $totals)) {
                $totals[$sale->payment_method] += (float) $sale->total;
            }
        }

        $sum = array_sum($totals);

        return collect($totals)
            ->reject(fn (float $total, string $key): bool => $key === PaymentMethods::CARD && $total <= 0)
            ->map(fn (float $total, string $key): array => [
                'key' => $key,
                'label' => PaymentMethods::label($key),
                'money' => $this->money($total),
                'share' => $sum > 0 ? round(($total / $sum) * 100, 1) : 0.0,
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{number: string, seller: string, method: string, methodKey: string, total: string, when: string, status: string, statusKey: string, summary: string, url: string}>
     */
    private function latestSales(): array
    {
        return Sale::query()
            ->with(['user', 'items.product'])
            ->latest()
            ->limit(6)
            ->get()
            ->map(fn (Sale $sale): array => [
                'number' => $sale->sale_number,
                'seller' => $sale->user?->name ?? '—',
                'method' => $sale->payment_method === PaymentMethods::MIXED
                    ? $sale->paymentSummary()
                    : PaymentMethods::label((string) $sale->payment_method),
                'methodKey' => (string) $sale->payment_method,
                'total' => $this->money((float) $sale->total, true),
                'when' => $sale->created_at?->locale('es')->diffForHumans() ?? '',
                'status' => $sale->status === 'cancelled' ? 'Cancelada' : 'Completada',
                'statusKey' => (string) $sale->status,
                'summary' => $sale->items
                    ->take(3)
                    ->map(fn ($item): string => $item->product_name.' · '.Product::formatQuantityWithUnit(
                        $item->quantity,
                        $item->unit ?: $item->product?->unit,
                    ))
                    ->implode(', '),
                'url' => SaleResource::getUrl('edit', ['record' => $sale]),
            ])
            ->all();
    }

    /**
     * @return list<array{rank: string, name: string, category: string, units: string, price: string, initial: string, url: string}>
     */
    private function topProducts(): array
    {
        $since = now()->subDays(30);

        return Product::query()
            ->with('category')
            ->where('active', true)
            ->withSum(['saleItems as units_sold' => function (Builder $query) use ($since): void {
                $query->whereHas('sale', fn (Builder $sale) => $sale
                    ->where('status', 'completed')
                    ->where('created_at', '>=', $since));
            }], 'quantity')
            ->orderByDesc('units_sold')
            ->limit(8)
            ->get()
            ->filter(fn (Product $product): bool => (float) $product->units_sold > 0)
            ->take(5)
            ->values()
            ->map(fn (Product $product, int $index): array => [
                'rank' => str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
                'name' => $product->name,
                'category' => $product->category?->name ?? 'Sin categoría',
                'units' => Product::formatQuantityWithUnit($product->units_sold, $product->unit),
                'price' => $this->money((float) $product->sale_price),
                'initial' => mb_strtoupper(mb_substr($product->name, 0, 1)),
                'url' => ProductResource::getUrl('index'),
            ])
            ->all();
    }

    /**
     * @return list<array{name: string, stock: string, min: string, initial: string, out: bool, url: string}>
     */
    private function stockRows(): array
    {
        return Product::query()
            ->where('active', true)
            ->whereColumn('stock', '<=', 'min_stock')
            ->where('min_stock', '>', 0)
            ->orderBy('stock')
            ->limit(5)
            ->get()
            ->map(fn (Product $product): array => [
                'name' => $product->name,
                'stock' => Product::formatQuantityWithUnit($product->stock, $product->unit),
                'min' => Product::formatQuantityWithUnit($product->min_stock, $product->unit),
                'initial' => mb_strtoupper(mb_substr($product->name, 0, 1)),
                'out' => (float) $product->stock <= 0,
                'url' => ProductResource::getUrl('index'),
            ])
            ->all();
    }

    private function money(float $amount, bool $decimals = false): string
    {
        return '$ '.number_format($amount, $decimals ? 2 : 0, ',', '.');
    }
}
