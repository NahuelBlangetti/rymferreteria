<?php

use App\Http\Middleware\NotifyHttpErrorsToDiscord;
use App\Services\DiscordNotifier;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->append(\App\Http\Middleware\LogSlowRequests::class);

        $middleware->web(append: [
            \App\Http\Middleware\SecurityHeaders::class,
            NotifyHttpErrorsToDiscord::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // La API del print-agent responde siempre JSON (422, 404, etc.),
        // aunque el agente no mande "Accept: application/json".
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson(),
        );

        $notifyDiscord = function (Throwable $exception): void {
            if (! app()->environment('production')) {
                return;
            }

            if (! config('services.discord.webhook_url')) {
                return;
            }

            (new DiscordNotifier())->notifyException($exception);
        };

        $exceptions->reportable(function (Throwable $exception) use ($notifyDiscord): void {
            if ($exception instanceof HttpExceptionInterface) {
                return;
            }

            if ($exception instanceof \Illuminate\Queue\MaxAttemptsExceededException) {
                return;
            }

            $notifyDiscord($exception);
        });
    })->create();
