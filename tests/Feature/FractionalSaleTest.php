<?php

namespace Tests\Feature;

use App\Filament\Pages\CargarProductos;
use App\Filament\Pages\CrearVenta;
use App\Filament\Resources\Sales\Pages\EditSale;
use App\Filament\Resources\Sales\Pages\ListSales;
use App\Models\CashRegister;
use App\Models\Product;
use App\Models\SaleItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class FractionalSaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_quick_load_stocks_oil_by_the_liter(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CargarProductos::class)
            ->set('unit', 'litro')
            ->set('productName', 'Aceite a granel')
            ->set('salePrice', '8000')
            ->set('stockInput', '12.5')
            ->call('saveProduct');

        $product = Product::query()->where('name', 'Aceite a granel')->first();

        $this->assertNotNull($product);
        $this->assertSame('litro', $product->unit);
        $this->assertEquals(12.5, (float) $product->stock);
        $this->assertEquals(8000, (float) $product->sale_price);
    }

    public function test_pos_sells_liters_and_the_sale_detail_lists_them(): void
    {
        $user = User::factory()->create();
        $product = Product::create([
            'name' => 'Aceite a granel',
            'unit' => 'litro',
            'sale_price' => 8000,
            'cost_price' => 4000,
            'stock' => 20,
            'active' => true,
        ]);
        CashRegister::create([
            'user_id' => $user->id,
            'opening_amount' => 0,
            'opened_at' => now(),
            'status' => 'open',
        ]);

        Livewire::actingAs($user)
            ->test(CrearVenta::class)
            ->set('printTicket', false)
            ->call('addToCart', $product->id)
            ->call('updateQuantity', 0, '2.5')
            ->call('togglePaymentMethod', 'cash')
            ->call('confirmSale');

        $product->refresh();
        $item = SaleItem::query()->first();

        $this->assertEquals(17.5, (float) $product->stock);
        $this->assertNotNull($item);
        $this->assertSame('litro', $item->unit);
        $this->assertEquals(2.5, (float) $item->quantity);
        $this->assertEquals(20000, (float) $item->subtotal);

        Livewire::actingAs($user)
            ->test(ListSales::class)
            ->assertSee('Aceite a granel')
            ->assertSee('2,5 L');

        Livewire::actingAs($user)
            ->test(EditSale::class, ['record' => $item->sale_id])
            ->assertSee('Aceite a granel')
            ->assertSee('2,5 L');
    }
}
