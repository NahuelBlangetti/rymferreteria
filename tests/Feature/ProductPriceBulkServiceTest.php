<?php

namespace Tests\Feature;

use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\ProductPriceBulkService;
use App\Support\PriceRounding;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Hidden;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ProductPriceBulkServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    public function test_cost_keep_margin_rounds_sale_price_up_to_the_chosen_step(): void
    {
        $product = $this->product(cost: 1000, sale: 1300, margin: 30);

        $updated = app(ProductPriceBulkService::class)->applyPercentage(
            collect([$product]),
            10,
            ProductPriceBulkService::MODE_COST_KEEP_MARGIN,
            50,
            PriceRounding::MODE_UP,
        );

        $product->refresh();

        $this->assertSame(1, $updated);
        $this->assertEquals(1100.0, (float) $product->cost_price);
        $this->assertEquals(1450.0, (float) $product->sale_price);
    }

    public function test_sale_only_rounds_the_new_sale_price(): void
    {
        $product = $this->product(cost: 1000, sale: 1300, margin: 30);

        app(ProductPriceBulkService::class)->applyPercentage(
            collect([$product]),
            10,
            ProductPriceBulkService::MODE_SALE_ONLY,
            100,
            PriceRounding::MODE_UP,
        );

        $product->refresh();

        $this->assertEquals(1000.0, (float) $product->cost_price);
        $this->assertEquals(1500.0, (float) $product->sale_price);
    }

    public function test_adjust_prices_modal_explains_the_choice_with_an_example(): void
    {
        $component = Livewire::actingAs(auth()->user())
            ->test(ListProducts::class)
            ->mountAction('adjustPrices');

        $component->assertSchemaStateSet([
            'percentage' => 30,
            'mode' => ProductPriceBulkService::MODE_COST_KEEP_MARGIN,
            'rounding_step' => 0,
            'rounding_mode' => PriceRounding::MODE_NEAREST,
        ]);

        $component->setActionData([
            'percentage' => 7,
            'rounding_step' => 10,
            'rounding_mode' => PriceRounding::MODE_NEAREST,
        ]);

        $page = $component->instance();
        $schema = \Closure::bind(fn () => $this->getMountedActionSchema(), $page, $page)();
        $fields = $schema->getFlatComponents(withActions: false, withHidden: true);

        $this->assertSame('Qué precios subir', $fields['mode']->getLabel());
        $this->assertSame(
            'Solo el precio de venta',
            $fields['mode']->getOptions()[ProductPriceBulkService::MODE_SALE_ONLY],
        );
        $this->assertStringContainsString(
            'El costo queda igual',
            (string) $fields['mode']->getDescription(ProductPriceBulkService::MODE_SALE_ONLY),
        );
        $this->assertSame('A la decena', $fields['rounding_step']->getOptions()[10]);
        $this->assertSame('A la centena', $fields['rounding_step']->getOptions()[100]);
        $this->assertSame('$1.694 pasa a $1.690.', (string) $fields['rounding_step']->getDescription(10));
        $this->assertSame('$1.694 pasa a $1.700.', (string) $fields['rounding_step']->getDescription(100));
        $this->assertArrayNotHasKey(50, $fields['rounding_step']->getOptions());
        $this->assertInstanceOf(Hidden::class, $fields['rounding_mode']);
    }

    public function test_products_bulk_action_applies_rounding_from_the_modal(): void
    {
        $product = $this->product(cost: 1000, sale: 1300, margin: 30);

        Livewire::actingAs(auth()->user())
            ->test(ListProducts::class)
            ->selectTableRecords([$product->id])
            ->callAction(
                TestAction::make('adjustPrices')->table()->bulk(),
                [
                    'percentage' => 10,
                    'mode' => ProductPriceBulkService::MODE_COST_KEEP_MARGIN,
                    'rounding_step' => 100,
                    'rounding_mode' => PriceRounding::MODE_NEAREST,
                ],
            );

        $product->refresh();

        $this->assertEquals(1100.0, (float) $product->cost_price);
        $this->assertEquals(1400.0, (float) $product->sale_price);
    }

    public function test_preview_shows_different_results_for_each_mode(): void
    {
        $service = app(ProductPriceBulkService::class);

        $keepMargin = $service->preview(1000, 1500, 30, 30, ProductPriceBulkService::MODE_COST_KEEP_MARGIN);
        $saleOnly = $service->preview(1000, 1500, 30, 30, ProductPriceBulkService::MODE_SALE_ONLY);
        $both = $service->preview(1000, 1500, 30, 30, ProductPriceBulkService::MODE_BOTH);

        $this->assertEquals(['cost' => 1300.0, 'sale' => 1690.0, 'margin' => 30.0], $keepMargin);
        $this->assertEquals(['cost' => 1000.0, 'sale' => 1950.0, 'margin' => 95.0], $saleOnly);
        $this->assertEquals(['cost' => 1300.0, 'sale' => 1950.0, 'margin' => 50.0], $both);
    }

    public function test_rounding_to_the_hundred_turns_1690_into_1700(): void
    {
        $this->assertEquals(1700.0, PriceRounding::round(1690, 100, PriceRounding::MODE_NEAREST));
        $this->assertEquals(1700.0, PriceRounding::round(1690, 100, PriceRounding::MODE_UP));
        $this->assertSame('$1.690 pasa a $1.700', PriceRounding::phrase(1690, 100));

        $help = PriceRounding::modeHelp(1690, 100, PriceRounding::MODE_NEAREST);

        $this->assertStringContainsString('$1.690 pasa a $1.700', $help);
        $this->assertStringContainsString('$1.640', $help);
        $this->assertStringContainsString('$1.600', $help);
    }

    public function test_without_rounding_keeps_cent_precision(): void
    {
        $product = $this->product(cost: 1000, sale: 1300, margin: 30);

        app(ProductPriceBulkService::class)->applyPercentage(
            collect([$product]),
            10,
            ProductPriceBulkService::MODE_COST_KEEP_MARGIN,
        );

        $product->refresh();

        $this->assertEquals(1100.0, (float) $product->cost_price);
        $this->assertEquals(1430.0, (float) $product->sale_price);
    }

    private function product(float $cost, float $sale, float $margin): Product
    {
        $category = Category::create([
            'name' => 'Herramientas',
            'slug' => 'herramientas-'.uniqid(),
        ]);

        return Product::create([
            'category_id' => $category->id,
            'name' => 'Martillo',
            'cost_price' => $cost,
            'sale_price' => $sale,
            'margin_percentage' => $margin,
            'stock' => 10,
            'unit' => 'unidad',
            'active' => true,
        ]);
    }
}
