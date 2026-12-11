<?php

namespace Tests\Feature;

use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Category;
use App\Models\PrintJob;
use App\Models\Product;
use App\Models\User;
use App\Services\Printing\RemotePrintQueue;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class RemotePrintJobsTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-print-agent-token-0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.print_agent.remote_enabled' => true,
            'services.print_agent.token' => self::TOKEN,
            'services.print_agent.labels.destination' => 'product_labels',
            'services.print_agent.labels.max_copies' => 5,
        ]);
    }

    public function test_print_label_action_queues_a_zpl_job_for_the_logical_destination(): void
    {
        $user = User::factory()->create();
        $product = $this->product('Martillo ^XZ ~JA', '7791234567893');

        Livewire::actingAs($user)
            ->test(ListProducts::class)
            ->callAction(TestAction::make('printLabel')->table($product), ['copies' => 3])
            ->assertHasNoActionErrors()
            ->assertNotDispatched('print-escpos-ticket')
            ->assertNotified('Etiqueta enviada a la etiquetadora');

        $job = PrintJob::query()->sole();

        $this->assertSame(PrintJob::STATUS_PENDING, $job->status);
        $this->assertSame('product_labels', $job->destination);
        $this->assertSame(PrintJob::FORMAT_ZPL, $job->format);
        $this->assertSame(3, $job->copies);
        $this->assertSame($user->id, $job->user_id);
        $this->assertSame(400, $job->meta['media']['width_dots']);
        $this->assertSame(240, $job->meta['media']['height_dots']);

        $this->assertStringStartsWith('^XA', $job->content);
        $this->assertStringContainsString('^PW400', $job->content);
        $this->assertStringContainsString('^LL240', $job->content);
        $this->assertStringContainsString('^PQ3', $job->content);
        $this->assertStringContainsString('^FD7791234567893^FS', $job->content);
        $this->assertStringContainsString('^FDMartillo _5EXZ _7EJA^FS', $job->content);
        $this->assertStringNotContainsString('1.000,00', $job->content, 'La etiqueta adhesiva no lleva precio.');
        $this->assertSame(1, substr_count($job->content, '^XZ'), 'El nombre no debe poder cerrar el formato.');
    }

    public function test_copies_must_be_between_one_and_the_configured_maximum(): void
    {
        $user = User::factory()->create();
        $product = $this->product('Martillo', '7791234567893');

        foreach ([0, 6, 2.5] as $copies) {
            Livewire::actingAs($user)
                ->test(ListProducts::class)
                ->callAction(TestAction::make('printLabel')->table($product), ['copies' => $copies])
                ->assertHasActionErrors(['copies']);
        }

        $this->assertSame(0, PrintJob::query()->count());

        $this->expectException(InvalidArgumentException::class);
        app(RemotePrintQueue::class)->queueProductLabels([$product], 6);
    }

    public function test_agent_endpoints_require_a_valid_token(): void
    {
        $body = ['destination' => 'product_labels', 'request_id' => (string) Str::uuid()];

        $this->postJson('/api/print-agent/jobs/claim', $body)->assertUnauthorized();
        $this->withToken('wrong-token-wrong-token-wrong-token')
            ->postJson('/api/print-agent/jobs/claim', $body)
            ->assertUnauthorized();

        config(['services.print_agent.remote_enabled' => false]);
        $this->withToken(self::TOKEN)->postJson('/api/print-agent/jobs/claim', $body)->assertStatus(503);

        config(['services.print_agent.remote_enabled' => true, 'services.print_agent.token' => null]);
        $this->withToken(self::TOKEN)->postJson('/api/print-agent/jobs/claim', $body)->assertStatus(503);
    }

    public function test_agent_claims_the_oldest_pending_job_of_its_destination(): void
    {
        $otherDestination = $this->job('shipping_labels');
        $oldest = $this->job();
        $newest = $this->job();

        $response = $this->claim((string) Str::uuid())
            ->assertOk()
            ->assertJsonPath('data.id', $oldest->uuid)
            ->assertJsonPath('data.status', PrintJob::STATUS_PROCESSING)
            ->assertJsonPath('data.format', PrintJob::FORMAT_ZPL)
            ->assertJsonPath('data.content', $oldest->content);

        $this->assertNotNull($response->json('data.claimed_at'));
        $this->assertSame(PrintJob::STATUS_PROCESSING, $oldest->fresh()->status);
        $this->assertSame(PrintJob::STATUS_PENDING, $newest->fresh()->status);
        $this->assertSame(PrintJob::STATUS_PENDING, $otherDestination->fresh()->status);
    }

    public function test_a_claimed_job_is_never_handed_out_twice(): void
    {
        $job = $this->job();
        $requestId = (string) Str::uuid();

        $this->claim($requestId)->assertOk()->assertJsonPath('data.id', $job->uuid);

        // El agente no recibió la respuesta y reintenta con el mismo request_id.
        $this->claim($requestId)->assertOk()->assertJsonPath('data.id', $job->uuid);

        // Otro reclamo (u otro agente) ya no lo recibe.
        $this->claim((string) Str::uuid())->assertNoContent();

        $this->assertSame(PrintJob::STATUS_PROCESSING, $job->fresh()->status);
    }

    public function test_completion_is_idempotent_and_notifies_the_requester_once(): void
    {
        $user = User::factory()->create();
        $job = $this->job(user: $user);

        $this->agent()->postJson("/api/print-agent/jobs/{$job->uuid}/complete")->assertStatus(409);

        $this->claim((string) Str::uuid())->assertOk();

        $this->agent()->postJson("/api/print-agent/jobs/{$job->uuid}/complete")
            ->assertOk()
            ->assertJsonPath('data.status', PrintJob::STATUS_COMPLETED)
            ->assertJsonMissingPath('data.content');

        // Confirmación repetida: mismo resultado, sin otro aviso.
        $this->agent()->postJson("/api/print-agent/jobs/{$job->uuid}/complete")
            ->assertOk()
            ->assertJsonPath('data.status', PrintJob::STATUS_COMPLETED);

        $this->agent()->postJson("/api/print-agent/jobs/{$job->uuid}/fail", ['error' => 'tarde'])->assertStatus(409);

        $this->assertNotNull($job->fresh()->completed_at);
        $this->assertSame(1, $user->notifications()->count());
        $this->assertSame('Etiqueta impresa', $user->notifications()->first()->data['title']);
    }

    public function test_a_failure_stores_the_error_message(): void
    {
        $user = User::factory()->create();
        $job = $this->job(user: $user);
        $this->claim((string) Str::uuid())->assertOk();

        // Sin "Accept: application/json" igual responde JSON, no una redirección.
        $this->agent()->post("/api/print-agent/jobs/{$job->uuid}/fail")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['error']);

        $this->agent()->postJson("/api/print-agent/jobs/{$job->uuid}/fail", ['error' => 'Impresora sin papel'])
            ->assertOk()
            ->assertJsonPath('data.status', PrintJob::STATUS_FAILED)
            ->assertJsonPath('data.error_message', 'Impresora sin papel');

        $this->agent()->postJson("/api/print-agent/jobs/{$job->uuid}/fail", ['error' => 'Otro error'])->assertOk();
        $this->agent()->postJson("/api/print-agent/jobs/{$job->uuid}/complete")->assertStatus(409);

        $job->refresh();
        $this->assertSame(PrintJob::STATUS_FAILED, $job->status);
        $this->assertSame('Impresora sin papel', $job->error_message);
        $this->assertNotNull($job->failed_at);
        $this->assertSame(1, $user->notifications()->count());
    }

    private function agent(): static
    {
        return $this->withToken(self::TOKEN);
    }

    private function claim(string $requestId, string $destination = 'product_labels'): TestResponse
    {
        return $this->agent()->postJson('/api/print-agent/jobs/claim', [
            'destination' => $destination,
            'request_id' => $requestId,
        ]);
    }

    private function job(string $destination = 'product_labels', ?User $user = null): PrintJob
    {
        return PrintJob::create([
            'user_id' => $user?->id,
            'destination' => $destination,
            'type' => PrintJob::TYPE_PRODUCT_LABEL,
            'format' => PrintJob::FORMAT_ZPL,
            'content' => "^XA^FDEtiqueta {$destination}^FS^PQ1^XZ",
            'copies' => 1,
            'description' => 'Martillo',
            'status' => PrintJob::STATUS_PENDING,
        ]);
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
            'cost_price' => 700,
            'stock' => 10,
            'min_stock' => 0,
            'unit' => 'unidad',
            'active' => true,
        ]);
    }
}
