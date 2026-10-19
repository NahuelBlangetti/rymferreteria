<?php

namespace App\Services\Reports;

use App\Models\CashRegister;
use App\Models\CashRegisterEntry;
use App\Models\PriceHistory;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Support\PaymentMethods;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class MonthlyReportBuilder
{
    /**
     * @return array<string, mixed>
     */
    public function build(Carbon $month): array
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();
        $current = $this->summarize($start, $end, true);

        $selected = $start->format('Y-m');
        $withSales = $this->monthsWithSales();
        $previousKey = collect($withSales)->first(fn (string $ym): bool => $ym < $selected);
        $previousStart = is_string($previousKey)
            ? Carbon::createFromFormat('!Y-m', $previousKey)->startOfMonth()
            : null;
        $previous = $previousStart
            ? $this->summarize($previousStart, $previousStart->copy()->endOfMonth(), false)
            : ['revenue' => 0.0, 'profit' => 0.0, 'tickets' => 0];

        $trendKeys = collect($withSales)
            ->filter(fn (string $ym): bool => $ym <= $selected)
            ->take(6)
            ->reverse()
            ->values();

        if ($trendKeys->isEmpty()) {
            $trendKeys = collect([$selected]);
        }

        $trend = [];

        foreach ($trendKeys as $ym) {
            $point = Carbon::createFromFormat('!Y-m', $ym)->startOfMonth();
            $slice = $ym === $selected
                ? $current
                : $this->summarize($point, $point->copy()->endOfMonth(), false);

            $trend[] = [
                'label' => ucfirst($point->locale('es')->isoFormat('MMM YYYY')),
                'revenue' => $slice['revenue'],
                'profit' => $slice['profit'],
            ];
        }

        $maxTrend = max(1.0, ...array_map(fn (array $point): float => (float) $point['revenue'], $trend));

        foreach ($trend as $index => $point) {
            $trend[$index]['height'] = max(8, (int) round(($point['revenue'] / $maxTrend) * 100));
        }

        return [
            'month' => $start->format('Y-m'),
            'label' => ucfirst($start->locale('es')->isoFormat('MMMM YYYY')),
            'revenue' => $current['revenue'],
            'tickets' => $current['tickets'],
            'average_ticket' => $current['tickets'] > 0 ? $current['revenue'] / $current['tickets'] : 0.0,
            'discounts' => $current['discounts'],
            'cost' => $current['cost'],
            'profit' => $current['profit'],
            'margin' => $current['revenue'] > 0 ? ($current['profit'] / $current['revenue']) * 100 : 0.0,
            'units' => $current['units'],
            'unknown_units' => $current['unknown_units'],
            'unknown_revenue' => $current['unknown_revenue'],
            'unknown_products' => $current['unknown_products'],
            'payments' => $current['payments'],
            'categories' => $current['categories'],
            'products' => $current['products'],
            'days' => $current['days'],
            'previous_label' => $previousStart
                ? ucfirst($previousStart->locale('es')->isoFormat('MMMM'))
                : '',
            'previous_revenue' => $previous['revenue'],
            'previous_profit' => $previous['profit'],
            'previous_tickets' => $previous['tickets'],
            'revenue_delta' => $this->delta($current['revenue'], $previous['revenue']),
            'profit_delta' => $this->delta($current['profit'], $previous['profit']),
            'tickets_delta' => $this->delta((float) $current['tickets'], (float) $previous['tickets']),
            'trend' => $trend,
            'cash' => $this->cash($start, $end),
        ];
    }

    /**
     * Meses YYYY-MM con al menos una venta completada, del más reciente al más viejo.
     *
     * @return list<string>
     */
    public function monthsWithSales(): array
    {
        return Sale::query()
            ->where('status', 'completed')
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as ym")
            ->distinct()
            ->orderByDesc('ym')
            ->pluck('ym')
            ->map(fn (mixed $ym): string => (string) $ym)
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function summarize(Carbon $start, Carbon $end, bool $breakdown): array
    {
        $sales = Sale::query()
            ->with('payments')
            ->where('status', 'completed')
            ->whereBetween('created_at', [$start, $end])
            ->get(['id', 'total', 'discount', 'payment_method', 'created_at']);

        $items = SaleItem::query()
            ->select([
                'sale_items.product_id',
                'sale_items.product_name',
                'sale_items.quantity',
                'sale_items.subtotal',
                'sales.subtotal as sale_subtotal',
                'sales.total as sale_total',
                'sales.created_at as sold_at',
                'products.cost_price',
                'categories.name as category_name',
            ])
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->leftJoin('products', 'products.id', '=', 'sale_items.product_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->where('sales.status', 'completed')
            ->whereNull('sales.deleted_at')
            ->whereBetween('sales.created_at', [$start, $end])
            ->get();

        $histories = PriceHistory::query()
            ->whereIn('product_id', $items->pluck('product_id')->filter()->unique()->all())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->groupBy('product_id');

        $cost = 0.0;
        $unknownUnits = 0.0;
        $unknownRevenue = 0.0;
        $units = 0.0;
        $categories = [];
        $products = [];
        $unknownProducts = [];

        foreach ($items as $item) {
            $quantity = (float) $item->quantity;
            $saleSubtotal = (float) $item->sale_subtotal;
            $share = $saleSubtotal > 0 ? ((float) $item->subtotal / $saleSubtotal) : 0;
            $revenue = (float) $item->sale_total * $share;
            $resolved = $this->costAt(
                $item->product_id ? (int) $item->product_id : null,
                Carbon::parse($item->sold_at),
                (float) $item->cost_price,
                $histories,
            );
            $lineCost = $resolved['cost'] * $quantity;
            $units += $quantity;
            $cost += $lineCost;

            if (! $resolved['known']) {
                $unknownUnits += $quantity;
                $unknownRevenue += $revenue;
                $unknownKey = (string) $item->product_name;
                $unknownProducts[$unknownKey] ??= ['name' => $unknownKey, 'units' => 0.0, 'revenue' => 0.0];
                $unknownProducts[$unknownKey]['units'] += $quantity;
                $unknownProducts[$unknownKey]['revenue'] += $revenue;
            }

            if (! $breakdown) {
                continue;
            }

            $category = $item->category_name ?: 'Sin categoría';
            $categories[$category] ??= ['name' => $category, 'units' => 0.0, 'revenue' => 0.0, 'cost' => 0.0, 'profit' => 0.0];
            $categories[$category]['units'] += $quantity;
            $categories[$category]['revenue'] += $revenue;
            $categories[$category]['cost'] += $lineCost;
            $categories[$category]['profit'] += $revenue - $lineCost;

            $productKey = ($item->product_id ?: '0').'|'.$item->product_name;
            $products[$productKey] ??= [
                'name' => (string) $item->product_name,
                'category' => $category,
                'units' => 0.0,
                'revenue' => 0.0,
                'cost' => 0.0,
                'profit' => 0.0,
                'known' => $resolved['known'],
            ];
            $products[$productKey]['units'] += $quantity;
            $products[$productKey]['revenue'] += $revenue;
            $products[$productKey]['cost'] += $lineCost;
            $products[$productKey]['profit'] += $revenue - $lineCost;
            $products[$productKey]['known'] = $products[$productKey]['known'] && $resolved['known'];
        }

        $revenue = (float) $sales->sum('total');
        $paymentTotals = [
            PaymentMethods::CASH => 0.0,
            PaymentMethods::TRANSFER => 0.0,
            PaymentMethods::DEBIT => 0.0,
            PaymentMethods::CREDIT => 0.0,
            PaymentMethods::CARD => 0.0,
        ];

        foreach ($sales as $sale) {
            if ($sale->payment_method === PaymentMethods::MIXED && $sale->payments->isNotEmpty()) {
                foreach ($sale->payments as $payment) {
                    $this->accumulatePayment($paymentTotals, (string) $payment->method, (float) $payment->amount);
                }

                continue;
            }

            $this->accumulatePayment($paymentTotals, (string) $sale->payment_method, (float) $sale->total);
        }

        $payments = collect($paymentTotals)
            ->reject(fn (float $total, string $method): bool => $method === PaymentMethods::CARD && $total <= 0)
            ->map(fn (float $total, string $method): array => [
                'key' => $method,
                'label' => PaymentMethods::label($method),
                'total' => $total,
            ])
            ->values()
            ->all();

        $days = [];

        if ($breakdown) {
            $byDay = $sales->groupBy(fn (Sale $sale) => $sale->created_at->toDateString());
            $cursor = $start->copy()->startOfDay();
            $last = $end->copy()->startOfDay();
            $maxDay = 0.0;
            $built = [];

            while ($cursor->lte($last)) {
                $dayTotal = (float) $byDay->get($cursor->toDateString(), collect())->sum('total');
                $maxDay = max($maxDay, $dayTotal);
                $built[] = [
                    'number' => $cursor->format('d'),
                    'total' => $dayTotal,
                ];
                $cursor->addDay();
            }

            foreach ($built as $day) {
                $days[] = [
                    'number' => $day['number'],
                    'total' => $day['total'],
                    'height' => $maxDay > 0 ? max(8, (int) round(($day['total'] / $maxDay) * 100)) : 8,
                ];
            }
        }

        return [
            'revenue' => $revenue,
            'tickets' => $sales->count(),
            'discounts' => (float) $sales->sum('discount'),
            'cost' => $cost,
            'profit' => $revenue - $cost,
            'units' => $units,
            'unknown_units' => $unknownUnits,
            'unknown_revenue' => $unknownRevenue,
            'unknown_products' => collect($unknownProducts)->sortByDesc('revenue')->values()->all(),
            'payments' => $payments,
            'categories' => collect($categories)->sortByDesc('revenue')->values()->all(),
            'products' => collect($products)->sortByDesc('profit')->values()->all(),
            'days' => $days,
        ];
    }

    /**
     * @param  array<string, float>  $totals
     */
    private function accumulatePayment(array &$totals, string $method, float $amount): void
    {
        if (! array_key_exists($method, $totals)) {
            return;
        }

        $totals[$method] += $amount;
    }

    /**
     * @param  Collection<int|string, Collection<int, PriceHistory>>  $histories
     * @return array{cost: float, known: bool}
     */
    private function costAt(?int $productId, Carbon $soldAt, float $currentCost, Collection $histories): array
    {
        $rows = $productId ? $histories->get($productId, collect()) : collect();
        $before = null;
        $after = null;

        foreach ($rows as $row) {
            if ($row->created_at->lessThanOrEqualTo($soldAt)) {
                $before = $row;
            } elseif ($after === null) {
                $after = $row;
            }
        }

        $cost = $before
            ? (float) $before->new_cost_price
            : ($after ? (float) $after->old_cost_price : $currentCost);

        return [
            'cost' => max(0, $cost),
            'known' => $cost > 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cash(Carbon $start, Carbon $end): array
    {
        $closings = CashRegister::query()
            ->where('status', 'closed')
            ->whereBetween('closed_at', [$start, $end])
            ->get(['difference']);

        $entries = CashRegisterEntry::query()
            ->whereBetween('created_at', [$start, $end])
            ->latest()
            ->get(['type', 'amount', 'description', 'created_at']);

        return [
            'closings' => $closings->count(),
            'difference' => (float) $closings->sum('difference'),
            'expenses' => (float) $entries->where('type', 'expense')->sum('amount'),
            'incomes' => (float) $entries->where('type', 'income')->sum('amount'),
            'expense_rows' => $entries
                ->where('type', 'expense')
                ->take(8)
                ->map(fn (CashRegisterEntry $entry): array => [
                    'description' => $entry->description,
                    'amount' => (float) $entry->amount,
                    'when' => $entry->created_at?->locale('es')->isoFormat('D MMM') ?? '',
                ])
                ->values()
                ->all(),
        ];
    }

    private function delta(float $current, float $previous): ?int
    {
        if ($previous == 0.0) {
            return $current == 0.0 ? 0 : null;
        }

        return (int) round((($current - $previous) / $previous) * 100);
    }
}
