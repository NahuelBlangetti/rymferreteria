<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\ReporteMensual;
use App\Models\CashRegister;
use App\Models\CashRegisterEntry;
use App\Models\Category;
use App\Models\PriceHistory;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\Reports\MonthlyReportBuilder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MonthlyReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_profit_uses_the_cost_in_effect_on_the_sale_date(): void
    {
        $user = User::factory()->create();
        $category = Category::create(['name' => 'Lubricantes']);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Aceite 20W50',
            'cost_price' => 2000,
            'sale_price' => 1500,
            'stock' => 10,
        ]);

        $soldAt = now()->startOfMonth()->addDays(2)->setTime(15, 0);
        $sale = $this->sale($user, $soldAt, 1500, 'cash');
        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'unit_price' => 1500,
            'quantity' => 1,
            'subtotal' => 1500,
        ]);

        $history = PriceHistory::create([
            'product_id' => $product->id,
            'user_id' => $user->id,
            'old_cost_price' => 500,
            'new_cost_price' => 2000,
            'old_sale_price' => 1500,
            'new_sale_price' => 1500,
        ]);
        $history->created_at = $soldAt->copy()->addDay();
        $history->save();

        $report = app(MonthlyReportBuilder::class)->build(now()->startOfMonth());

        $this->assertEquals(1500.0, $report['revenue']);
        $this->assertEquals(500.0, $report['cost']);
        $this->assertEquals(1000.0, $report['profit']);
        $this->assertSame('Lubricantes', $report['categories'][0]['name']);
        $this->assertEquals(0, $report['unknown_units']);
    }

    public function test_liter_quantity_multiplies_the_cost(): void
    {
        $user = User::factory()->create();
        $product = Product::create([
            'name' => 'Aceite a granel',
            'unit' => 'litro',
            'cost_price' => 4000,
            'sale_price' => 8000,
            'stock' => 20,
        ]);

        $sale = $this->sale($user, now(), 20000, 'cash', subtotal: 20000);
        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'unit' => 'litro',
            'unit_price' => 8000,
            'quantity' => 2.5,
            'subtotal' => 20000,
        ]);

        $report = app(MonthlyReportBuilder::class)->build(now()->startOfMonth());

        $this->assertEquals(20000.0, $report['revenue']);
        $this->assertEquals(10000.0, $report['cost']);
        $this->assertEquals(10000.0, $report['profit']);
        $this->assertEquals(2.5, $report['products'][0]['units']);
    }

    public function test_products_without_cost_are_flagged_and_cash_movements_are_included(): void
    {
        $user = User::factory()->create();
        $product = Product::create([
            'name' => 'Tornillo sin costo',
            'cost_price' => 0,
            'sale_price' => 8000,
            'stock' => 4,
        ]);

        $sale = $this->sale($user, now(), 8000, 'debit');
        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'unit_price' => 8000,
            'quantity' => 1,
            'subtotal' => 8000,
        ]);

        $register = CashRegister::create([
            'user_id' => $user->id,
            'opening_amount' => 10000,
            'closing_amount' => 9000,
            'expected_amount' => 10000,
            'difference' => -1000,
            'opened_at' => now()->subHours(8),
            'closed_at' => now()->subHour(),
            'status' => 'closed',
        ]);
        CashRegisterEntry::create([
            'cash_register_id' => $register->id,
            'type' => 'expense',
            'amount' => 2500,
            'description' => 'Flete',
        ]);

        $report = app(MonthlyReportBuilder::class)->build(now()->startOfMonth());

        $this->assertEquals(1, $report['unknown_units']);
        $this->assertEquals(8000.0, $report['unknown_revenue']);
        $this->assertEquals(8000.0, $report['profit']);
        $this->assertEquals(2500.0, $report['cash']['expenses']);
        $this->assertEquals(-1000.0, $report['cash']['difference']);
        $this->assertSame('Flete', $report['cash']['expense_rows'][0]['description']);
        $this->assertEquals(8000.0, collect($report['payments'])->firstWhere('key', 'debit')['total']);
    }

    public function test_report_pages_render(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->assertSee('Nueva venta')
            ->assertSee('Reporte del mes');

        Livewire::actingAs($user)
            ->test(ReporteMensual::class)
            ->assertSee('Ganancia bruta')
            ->assertSee('Descargar PDF');
    }

    private function sale(User $user, Carbon $soldAt, float $total, string $method, float $subtotal = 0): Sale
    {
        $sale = Sale::create([
            'user_id' => $user->id,
            'payment_method' => $method,
            'subtotal' => $subtotal > 0 ? $subtotal : $total,
            'discount' => 0,
            'total' => $total,
            'status' => 'completed',
        ]);
        $sale->created_at = $soldAt;
        $sale->save();

        return $sale;
    }
}
