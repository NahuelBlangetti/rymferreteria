<?php

namespace Tests\Feature;

use App\Filament\Pages\CrearVenta;
use App\Filament\Resources\CashRegisters\Pages\EditCashRegister;
use App\Filament\Resources\Sales\Pages\EditSale;
use App\Filament\Resources\Sales\RelationManagers\ItemsRelationManager;
use App\Models\CashRegister;
use App\Models\Category;
use App\Models\PaymentSurchargeSetting;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\Sales\SaleModificationService;
use App\Services\Tickets\SaleTicketEscPosBuilder;
use App\Support\PaymentMethods;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class SaleModificationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    private function product(string $name, float $price, float $stock = 100, string $unit = 'unidad'): Product
    {
        $category = Category::firstOrCreate(
            ['slug' => 'herramientas'],
            ['name' => 'Herramientas'],
        );

        return Product::create([
            'category_id' => $category->id,
            'name' => $name,
            'sale_price' => $price,
            'stock' => $stock,
            'unit' => $unit,
            'active' => true,
        ]);
    }

    private function register(): CashRegister
    {
        return CashRegister::create([
            'user_id' => $this->user->id,
            'opening_amount' => 0,
            'opened_at' => now(),
            'status' => 'open',
        ]);
    }

    /**
     * Venta hecha desde el POS, igual que en producción.
     *
     * @param  array<int, float>  $lines  product_id => cantidad
     */
    private function posSale(array $lines, string $method = 'cash'): Sale
    {
        $pos = Livewire::actingAs($this->user)
            ->test(CrearVenta::class)
            ->set('printTicket', false);

        $index = 0;

        foreach ($lines as $productId => $quantity) {
            $pos->call('addToCart', $productId)->call('updateQuantity', $index++, $quantity);
        }

        $pos->call('togglePaymentMethod', $method)->call('confirmSale');

        return Sale::query()->latest('id')->firstOrFail();
    }

    private function modifyPos(Sale $sale): Testable
    {
        return Livewire::actingAs($this->user)
            ->withQueryParams(['venta' => $sale->id])
            ->test(CrearVenta::class)
            ->set('printTicket', false);
    }

    private function line(Sale $sale, Product $product): SaleItem
    {
        return $sale->items()->where('product_id', $product->id)->firstOrFail();
    }

    public function test_exchange_on_a_later_shift_charges_only_the_difference(): void
    {
        $yesterday = $this->register();
        $small = $this->product('Martillo chico', 10000);
        $big = $this->product('Martillo grande', 12000);
        $sale = $this->posSale([$small->id => 1]);
        $yesterday->close(10000);
        $today = $this->register();

        $this->modifyPos($sale)
            ->assertSee("Modificando la venta {$sale->sale_number}")
            ->set("returnQuantities.{$this->line($sale, $small)->id}", 1)
            ->call('addToCart', $big->id)
            ->call('togglePaymentMethod', 'cash')
            ->assertSee('A cobrar')
            ->assertSee('Confirmar · cobrar $2.000,00')
            ->call('confirmSale')
            ->assertNotified("Venta {$sale->sale_number} modificada")
            ->assertSet('editingSaleId', null)
            ->assertSet('returnQuantities', []);

        $sale->refresh();
        $this->assertSame(1, Sale::count());
        $this->assertSame(['Martillo grande'], $sale->items->pluck('product_name')->all());
        $this->assertEquals(12000.0, (float) $sale->total);
        $this->assertEquals(12000.0, (float) $sale->subtotal);
        $this->assertSame(PaymentMethods::CASH, $sale->payment_method);
        $this->assertEquals(100.0, (float) $small->fresh()->stock);
        $this->assertEquals(99.0, (float) $big->fresh()->stock);

        // La caja de ayer no cambia; en la de hoy entraron solo los $2.000.
        $this->assertEquals(10000.0, $yesterday->fresh()->cashSalesTotal());
        $this->assertEquals(2000.0, $today->fresh()->cashSalesTotal());
        $this->assertEquals(2000.0, $today->fresh()->calculateExpectedAmount());

        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $small->id,
            'type' => 'in',
            'notes' => "Devolución en la venta {$sale->sale_number}",
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $big->id,
            'type' => 'out',
            'notes' => "Agregado a la venta {$sale->sale_number}",
        ]);
    }

    public function test_exchange_for_something_cheaper_refunds_the_difference(): void
    {
        $register = $this->register();
        $small = $this->product('Martillo chico', 10000);
        $pliers = $this->product('Pinza', 7000);
        $sale = $this->posSale([$small->id => 1]);

        $this->modifyPos($sale)
            ->set("returnQuantities.{$this->line($sale, $small)->id}", 1)
            ->call('addToCart', $pliers->id)
            ->call('togglePaymentMethod', 'cash')
            ->assertSee('A devolver')
            ->assertSee('Confirmar · devolver $3.000,00')
            ->call('confirmSale');

        $sale->refresh();
        $this->assertEquals(7000.0, (float) $sale->total);
        $this->assertSame(['Pinza'], $sale->items->pluck('product_name')->all());
        $this->assertEquals(7000.0, $register->fresh()->cashSalesTotal());
    }

    public function test_exchange_without_price_difference_needs_no_payment(): void
    {
        $register = $this->register();
        $red = $this->product('Pintura roja', 5000);
        $blue = $this->product('Pintura azul', 5000);
        $sale = $this->posSale([$red->id => 1]);

        $this->modifyPos($sale)
            ->set("returnQuantities.{$this->line($sale, $red)->id}", 1)
            ->call('addToCart', $blue->id)
            ->assertSee('Confirmar cambio sin diferencia')
            ->call('confirmSale')
            ->assertNotified("Venta {$sale->sale_number} modificada");

        $sale->refresh();
        $this->assertSame(['Pintura azul'], $sale->items->pluck('product_name')->all());
        $this->assertEquals(5000.0, (float) $sale->total);
        $this->assertCount(1, $sale->payments);
        $this->assertEquals(5000.0, $register->fresh()->cashSalesTotal());
        $this->assertEquals(100.0, (float) $red->fresh()->stock);
        $this->assertEquals(99.0, (float) $blue->fresh()->stock);
    }

    public function test_partial_return_of_a_line_keeps_the_rest(): void
    {
        $register = $this->register();
        $hammer = $this->product('Martillo', 10000);
        $screws = $this->product('Tornillos', 100);
        $sale = $this->posSale([$hammer->id => 1, $screws->id => 10]);

        $this->modifyPos($sale)
            ->set("returnQuantities.{$this->line($sale, $screws)->id}", 4)
            ->call('togglePaymentMethod', 'cash')
            ->call('confirmSale');

        $line = $this->line($sale, $screws);
        $this->assertEquals(6.0, (float) $line->quantity);
        $this->assertEquals(600.0, (float) $line->subtotal);
        $this->assertEquals(10600.0, (float) $sale->fresh()->total);
        $this->assertEquals(94.0, (float) $screws->fresh()->stock);
        $this->assertEquals(10600.0, $register->fresh()->cashSalesTotal());
    }

    public function test_adding_without_returning_charges_the_new_products(): void
    {
        $register = $this->register();
        $hammer = $this->product('Martillo', 10000);
        $nails = $this->product('Clavos', 250);
        $sale = $this->posSale([$hammer->id => 1]);

        $this->modifyPos($sale)
            ->call('addToCart', $nails->id)
            ->call('updateQuantity', 0, 2)
            ->call('togglePaymentMethod', 'cash')
            ->call('confirmSale');

        $sale->refresh();
        $this->assertCount(2, $sale->items);
        $this->assertEquals(10500.0, (float) $sale->total);
        $this->assertCount(1, $sale->payments);
        $this->assertEquals(10500.0, $register->fresh()->cashSalesTotal());
    }

    public function test_adding_the_same_product_at_the_same_price_merges_the_line(): void
    {
        $this->register();
        $hammer = $this->product('Martillo', 10000);
        $sale = $this->posSale([$hammer->id => 1]);

        $this->modifyPos($sale)
            ->call('addToCart', $hammer->id)
            ->call('togglePaymentMethod', 'cash')
            ->call('confirmSale');

        $sale->refresh();
        $this->assertCount(1, $sale->items);
        $this->assertEquals(2.0, (float) $sale->items->first()->quantity);
        $this->assertEquals(20000.0, (float) $sale->total);
    }

    public function test_difference_paid_with_another_method_turns_the_sale_mixed(): void
    {
        PaymentSurchargeSetting::current()->update(['debit_percentage' => 10]);

        $register = $this->register();
        $small = $this->product('Martillo chico', 10000);
        $big = $this->product('Martillo grande', 12000);
        $sale = $this->posSale([$small->id => 1], method: 'debit');

        $this->assertEquals(11000.0, (float) $sale->total);

        $this->modifyPos($sale)
            ->set("returnQuantities.{$this->line($sale, $small)->id}", 1)
            ->call('addToCart', $big->id)
            ->call('togglePaymentMethod', 'cash')
            ->call('confirmSale');

        // Lo devuelto se acredita a lo que pagó ($11.000 con recargo); lo nuevo, a precio efectivo.
        $sale->refresh();
        $this->assertEquals(12000.0, (float) $sale->total);
        $this->assertSame(PaymentMethods::MIXED, $sale->payment_method);
        $this->assertSame(
            [PaymentMethods::DEBIT => 11000.0, PaymentMethods::CASH => 1000.0],
            $sale->paymentTotalsByMethod(fresh: true),
        );
        $this->assertEquals(1000.0, $register->fresh()->cashSalesTotal());
    }

    public function test_refund_allows_a_single_method(): void
    {
        $this->register();
        $small = $this->product('Martillo chico', 10000);
        $pliers = $this->product('Pinza', 7000);
        $sale = $this->posSale([$small->id => 1]);

        $this->modifyPos($sale)
            ->set("returnQuantities.{$this->line($sale, $small)->id}", 1)
            ->call('addToCart', $pliers->id)
            ->call('togglePaymentMethod', 'cash')
            ->call('togglePaymentMethod', 'transfer')
            ->assertSet('selectedPaymentMethods', ['transfer']);
    }

    public function test_return_quantity_is_capped_at_what_was_sold(): void
    {
        $this->register();
        $screws = $this->product('Tornillos', 100);
        $hammer = $this->product('Martillo', 10000);
        $sale = $this->posSale([$hammer->id => 1, $screws->id => 10]);
        $lineId = $this->line($sale, $screws)->id;

        $this->modifyPos($sale)
            ->set("returnQuantities.{$lineId}", 25)
            ->assertSet("returnQuantities.{$lineId}", 10.0)
            ->set("returnQuantities.{$lineId}", 2.7)
            ->assertSet("returnQuantities.{$lineId}", 2.0);
    }

    public function test_returning_everything_without_taking_anything_asks_to_cancel(): void
    {
        $this->register();
        $hammer = $this->product('Martillo', 10000);
        $sale = $this->posSale([$hammer->id => 1]);

        $this->modifyPos($sale)
            ->set("returnQuantities.{$this->line($sale, $hammer)->id}", 1)
            ->call('togglePaymentMethod', 'cash')
            ->call('confirmSale')
            ->assertNotified('No se pudo modificar la venta');

        $this->assertEquals(10000.0, (float) $sale->fresh()->total);
        $this->assertEquals(99.0, (float) $hammer->fresh()->stock);
        $this->assertCount(1, $sale->fresh()->items);
    }

    public function test_service_rejects_returning_more_than_was_sold(): void
    {
        $register = $this->register();
        $screws = $this->product('Tornillos', 100);
        $hammer = $this->product('Martillo', 10000);
        $sale = $this->posSale([$hammer->id => 1, $screws->id => 2]);

        $this->expectException(RuntimeException::class);

        app(SaleModificationService::class)->modify(
            $sale->id,
            [$this->line($sale, $screws)->id => 3],
            [],
            [['method' => 'cash', 'amount' => -300]],
            $register,
            $this->user->id,
        );
    }

    public function test_service_rejects_a_payment_that_does_not_match_the_difference(): void
    {
        $register = $this->register();
        $small = $this->product('Martillo chico', 10000);
        $big = $this->product('Martillo grande', 12000);
        $sale = $this->posSale([$small->id => 1]);

        try {
            app(SaleModificationService::class)->modify(
                $sale->id,
                [$this->line($sale, $small)->id => 1],
                [['product_id' => $big->id, 'name' => 'Martillo grande', 'unit' => 'unidad', 'unit_price' => 12000, 'quantity' => 1, 'subtotal' => 12000]],
                [['method' => 'cash', 'amount' => 12000]],
                $register,
                $this->user->id,
            );
            $this->fail('Se esperaba una excepción.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('diferencia', $e->getMessage());
        }

        // Nada quedó a medias.
        $this->assertEquals(99.0, (float) $small->fresh()->stock);
        $this->assertEquals(100.0, (float) $big->fresh()->stock);
        $this->assertSame(['Martillo chico'], $sale->fresh()->items->pluck('product_name')->all());
    }

    public function test_cancelled_sale_cannot_be_modified(): void
    {
        $register = $this->register();
        $hammer = $this->product('Martillo', 10000);
        // Creada directo (sin POS) para no arrastrar notificaciones de otra llamada.
        $sale = Sale::create([
            'user_id' => $this->user->id,
            'cash_register_id' => $register->id,
            'payment_method' => 'cash',
            'subtotal' => 10000,
            'total' => 10000,
            'status' => 'cancelled',
        ]);

        Livewire::actingAs($this->user)
            ->withQueryParams(['venta' => $sale->id])
            ->test(CrearVenta::class)
            ->assertSet('editingSaleId', null)
            ->assertNotified('No se puede modificar esa venta');

        $this->expectException(RuntimeException::class);

        app(SaleModificationService::class)->modify(
            $sale->id,
            [],
            [['product_id' => $hammer->id, 'name' => 'Martillo', 'unit' => 'unidad', 'unit_price' => 10000, 'quantity' => 1, 'subtotal' => 10000]],
            [['method' => 'cash', 'amount' => 10000]],
            $register,
            $this->user->id,
        );
    }

    public function test_sale_detail_links_to_the_modification_screen(): void
    {
        $this->register();
        $hammer = $this->product('Martillo', 10000);
        $sale = $this->posSale([$hammer->id => 1]);

        Livewire::actingAs($this->user)
            ->test(ItemsRelationManager::class, [
                'ownerRecord' => $sale,
                'pageClass' => EditSale::class,
            ])
            ->assertActionVisible(TestAction::make('modifySale')->table())
            ->assertActionHasUrl(TestAction::make('modifySale')->table(), CrearVenta::getUrl(['venta' => $sale->id]));

        $sale->update(['status' => 'cancelled']);

        Livewire::actingAs($this->user)
            ->test(ItemsRelationManager::class, [
                'ownerRecord' => $sale->fresh(),
                'pageClass' => EditSale::class,
            ])
            ->assertActionHidden(TestAction::make('modifySale')->table());

        Livewire::actingAs($this->user)
            ->test(EditSale::class, ['record' => $sale->getRouteKey()])
            ->assertOk();
    }

    public function test_ticket_of_a_modified_sale_groups_payments_by_method(): void
    {
        $yesterday = $this->register();
        $small = $this->product('Martillo chico', 10000);
        $big = $this->product('Martillo grande', 12000);
        $sale = $this->posSale([$small->id => 1]);
        $yesterday->close(10000);
        $today = $this->register();

        $sale = app(SaleModificationService::class)->modify(
            $sale->id,
            [$this->line($sale, $small)->id => 1],
            [['product_id' => $big->id, 'name' => 'Martillo grande', 'unit' => 'unidad', 'unit_price' => 12000, 'quantity' => 1, 'subtotal' => 12000]],
            [['method' => 'cash', 'amount' => 2000]],
            $today,
            $this->user->id,
        );

        $ticket = app(SaleTicketEscPosBuilder::class)->build($sale);

        $this->assertStringContainsString('Martillo grande', $ticket);
        $this->assertStringNotContainsString('Martillo chico', $ticket);
        $this->assertStringContainsString('Medio de pago: Efectivo', $ticket);
        $this->assertStringNotContainsString('Pago mixto', $ticket);
    }

    public function test_reassigning_the_sale_register_moves_its_payments(): void
    {
        $first = $this->register();
        $hammer = $this->product('Martillo', 10000);
        $sale = $this->posSale([$hammer->id => 1]);
        $first->close(10000);
        $second = $this->register();

        $sale->update(['cash_register_id' => $second->id]);

        $this->assertEquals(0.0, $first->fresh()->cashSalesTotal());
        $this->assertEquals(10000.0, $second->fresh()->cashSalesTotal());
    }

    public function test_cash_register_with_payments_from_modified_sales_cannot_be_deleted(): void
    {
        $first = $this->register();
        $hammer = $this->product('Martillo', 10000);
        $nails = $this->product('Clavos', 300);
        $sale = $this->posSale([$hammer->id => 1]);
        $first->close(10000);
        $second = $this->register();

        app(SaleModificationService::class)->modify(
            $sale->id,
            [],
            [['product_id' => $nails->id, 'name' => 'Clavos', 'unit' => 'unidad', 'unit_price' => 300, 'quantity' => 1, 'subtotal' => 300]],
            [['method' => 'cash', 'amount' => 300]],
            $second,
            $this->user->id,
        );

        $second->close(300);
        $this->assertFalse($second->sales()->exists());

        Livewire::actingAs($this->user)
            ->test(EditCashRegister::class, ['record' => $second->getRouteKey()])
            ->callAction('delete')
            ->assertNotified('No se puede eliminar esta caja');

        $this->assertModelExists($second);
    }
}
