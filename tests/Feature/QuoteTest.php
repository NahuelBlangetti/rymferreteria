<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_quote_total_keeps_liter_quantities(): void
    {
        $customer = Customer::create(['name' => 'Juan', 'phone' => '111']);
        $quote = Quote::create([
            'customer_id' => $customer->id,
            'items' => [[
                'description' => 'Aceite a granel',
                'unit' => 'litro',
                'quantity' => 2.5,
                'unit_price' => 8000,
            ]],
        ]);

        $this->assertSame('Juan', $quote->customer_name);
        $this->assertEquals(20000, $quote->total);
        $this->assertSame('P-'.str_pad((string) $quote->id, 6, '0', STR_PAD_LEFT), $quote->quote_number);
    }

    public function test_quote_and_customer_pages_render(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/admin/presupuestos/create')->assertOk();
        $this->actingAs($user)->get('/admin/customers')->assertOk();
    }
}
