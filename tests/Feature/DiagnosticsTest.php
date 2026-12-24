<?php

namespace Tests\Feature;

use App\Services\DiscordNotifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Mockery;
use Tests\TestCase;

class DiagnosticsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.stores.file.path' => sys_get_temp_dir().'/rym-diagnostics-'.uniqid(),
            'services.discord.webhook_url' => 'https://discord.test/webhook',
        ]);
        Cache::purge('file');
    }

    public function test_failed_request_is_logged_without_form_values(): void
    {
        Route::post('/_prueba/{status}', fn (int $status) => response('', $status));
        $channel = Mockery::mock();
        $channel->shouldReceive('warning')->once()->withArgs(function (string $message, array $context): bool {
            return $context['estado'] === 503
                && $context['livewire'] === ['crear-venta:cobrar']
                && ! str_contains(json_encode($context), 'dato-privado');
        });
        Log::shouldReceive('channel')->once()->with('lentas')->andReturn($channel);

        $payload = ['components' => [[
            'snapshot' => json_encode(['memo' => ['name' => 'crear-venta'], 'data' => ['x' => 'dato-privado']]),
            'calls' => [['method' => 'cobrar', 'params' => ['dato-privado']]],
        ]]];

        $this->withServerVariables(['REQUEST_TIME_FLOAT' => microtime(true)]);
        $this->post('/_prueba/200', $payload)->assertOk();
        $this->post('/_prueba/503', $payload)->assertStatus(503);
    }

    public function test_slow_request_is_logged(): void
    {
        Route::get('/_prueba-lenta', fn () => 'ok');
        $channel = Mockery::mock();
        $channel->shouldReceive('warning')->once()->withArgs(fn ($message, array $context): bool => $context['total_ms'] >= 3000);
        Log::shouldReceive('channel')->once()->with('lentas')->andReturn($channel);

        $this->withServerVariables(['REQUEST_TIME_FLOAT' => microtime(true) - 3])->get('/_prueba-lenta')->assertOk();
    }

    public function test_repeated_exception_notifies_once_without_its_message(): void
    {
        Http::fake();
        $exception = new \RuntimeException('dato-privado');

        (new DiscordNotifier)->notifyException($exception);
        (new DiscordNotifier)->notifyException($exception);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => ! str_contains($request->body(), 'dato-privado')
            && str_contains($request->body(), 'DiagnosticsTest.php'));
    }

    public function test_discord_being_down_does_not_break_the_request(): void
    {
        Http::fake(fn () => throw new ConnectionException('sin red'));

        $this->assertFalse((new DiscordNotifier)->notify('t', 'd'));
    }
}
