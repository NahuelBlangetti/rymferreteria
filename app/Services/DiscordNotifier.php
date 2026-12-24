<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DiscordNotifier
{
    /**
     * Envía un embed al webhook de Discord configurado en services.discord.webhook_url.
     */
    public function notify(string $title, string $description, int $color = 0x5865F2): bool
    {
        $webhookUrl = config('services.discord.webhook_url');

        if (! $webhookUrl) {
            Log::warning('DiscordNotifier: DISCORD_WEBHOOK_URL no configurado.');

            return false;
        }

        try {
            $response = Http::connectTimeout(2)->timeout(4)->post($webhookUrl, [
                'embeds' => [[
                    'title' => $title,
                    'description' => $description,
                    'color' => $color,
                ]],
            ]);

            if ($response->failed()) {
                Log::error('DiscordNotifier: webhook respondió con error', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return false;
            }

            return true;
        } catch (\Throwable $exception) {
            Log::error('DiscordNotifier: no se pudo enviar la notificación', [
                'message' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    public function notifyOpenAiUsage(string $context, int $promptTokens, int $completionTokens, float $estimatedCost): void
    {
        $this->notify(
            'Uso de OpenAI',
            sprintf(
                "**Contexto:** %s\n**Tokens de entrada:** %s\n**Tokens de salida:** %s\n**Costo estimado (entrada):** USD %s",
                $context,
                number_format($promptTokens),
                number_format($completionTokens),
                number_format($estimatedCost, 4)
            ),
            0x10A37F
        );
    }

    public function notifyHttpError(int $status, string $url, string $method, ?string $user = null): void
    {
        $description = sprintf(
            "**HTTP:** %s\n**Ruta:** %s\n**Método:** %s",
            $status,
            $this->pathOnly($url),
            $method,
        );

        $this->notify(
            sprintf('[%s] Error HTTP %s', config('app.env'), $status),
            $description,
            0xED4245,
        );
    }

    public function notifyException(\Throwable $exception): void
    {
        $request = request();
        $path = $this->pathOnly($request?->fullUrl());

        // Un aviso cada 5 minutos por error y ruta: en una caída se repite en cada petición
        // y el envío demora la respuesta. En archivo, porque la base puede ser lo que falla.
        $cacheKey = 'discord-exception:'.sha1($exception::class.$path.$exception->getFile().$exception->getLine());

        if (! $this->firstInWindow($cacheKey)) {
            return;
        }

        // Sin el mensaje: el de una consulta incluye datos de clientes.
        $description = sprintf(
            "**Tipo:** %s\n**Código:** %s\n**Ruta:** %s\n**Método:** %s\n**Origen:** %s:%d\n_Se repite como máximo cada 5 minutos._",
            $exception::class,
            $exception->getCode(),
            $path,
            $request?->method() ?? '—',
            basename($exception->getFile()),
            $exception->getLine(),
        );

        if ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
            $description .= sprintf("\n**HTTP:** %s", $exception->getStatusCode());
        }

        $this->notify(
            sprintf('[%s] %s', config('app.env'), class_basename($exception)),
            $description,
            0xED4245,
        );
    }

    private function firstInWindow(string $cacheKey): bool
    {
        try {
            return Cache::store('file')->add($cacheKey, true, now()->addMinutes(5));
        } catch (\Throwable) {
            return true;
        }
    }

    private function pathOnly(?string $url): string
    {
        if ($url === null || $url === '') {
            return '—';
        }

        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) && $path !== '' ? $path : '—';
    }
}
