<?php

namespace Tests\Feature;

use App\Filament\Pages\CrearVenta;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CrearVentaScannerTest extends TestCase
{
    use RefreshDatabase;

    public function test_unknown_barcode_clears_the_search_and_keeps_the_not_found_message(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CrearVenta::class)
            ->call('addProduct', '7790001002003')
            ->assertDispatched('clear-product-search', query: '7790001002003')
            ->assertSet('productQuery', '')
            ->assertSet('missedProductQuery', '7790001002003')
            ->assertSet('searchResults', [])
            ->assertSet('cartItems', [])
            ->assertSee('No se encontraron productos para "7790001002003"', escape: false);
    }

    public function test_a_late_search_of_the_same_missing_barcode_does_not_restore_the_field(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CrearVenta::class)
            ->call('addProduct', '7790001002003')
            ->set('productQuery', '7790001002003')
            ->assertSet('productQuery', '')
            ->assertSet('missedProductQuery', '7790001002003')
            ->assertSee('No se encontraron productos para "7790001002003"', escape: false);
    }

    public function test_scanning_the_same_barcode_again_adds_the_product_once_it_exists(): void
    {
        $user = User::factory()->create();
        $component = Livewire::actingAs($user)
            ->test(CrearVenta::class)
            ->call('addProduct', '7790001002003');

        $this->product('Tornillo', '7790001002003');

        $component
            ->call('addProduct', '7790001002003')
            ->assertSet('productQuery', '')
            ->assertSet('missedProductQuery', null)
            ->assertSet('cartItems.0.name', 'Tornillo');
    }

    public function test_several_matches_keep_the_query_so_one_can_be_chosen(): void
    {
        $user = User::factory()->create();
        $this->product('Tornillo corto', '7790001002003');
        $this->product('Tornillo largo', '7790001002004');

        Livewire::actingAs($user)
            ->test(CrearVenta::class)
            ->call('addProduct', 'Tornillo')
            ->assertSet('productQuery', 'Tornillo')
            ->assertSet('missedProductQuery', null)
            ->assertCount('searchResults', 2)
            ->assertSet('cartItems', []);
    }

    public function test_known_barcode_adds_the_product_and_clears_the_search(): void
    {
        $user = User::factory()->create();
        $this->product('Martillo', '7790001002003');

        Livewire::actingAs($user)
            ->test(CrearVenta::class)
            ->call('addProduct', '7790001002003')
            ->assertSet('productQuery', '')
            ->assertSet('missedProductQuery', null)
            ->assertSet('cartItems.0.name', 'Martillo');
    }

    private function product(string $name, string $barcode): Product
    {
        $category = Category::create([
            'name' => 'Herramientas',
            'slug' => 'herramientas-'.uniqid(),
        ]);

        return Product::create([
            'category_id' => $category->id,
            'name' => $name,
            'barcode' => $barcode,
            'sale_price' => 1000,
            'stock' => 10,
            'active' => true,
        ]);
    }
}
