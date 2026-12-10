<?php

namespace App\Http\Middleware;

use App\Services\Printing\RemotePrintQueue;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autentica al print-agent remoto con un token compartido
 * (Authorization: Bearer <PRINT_AGENT_TOKEN>). El proyecto no tiene
 * Sanctum ni usuarios de API: el agente no es una persona, así que no se
 * le crea un usuario del panel.
 */
class AuthenticatePrintAgent
{
    public const MIN_TOKEN_LENGTH = 32;

    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.print_agent.token');

        if (strlen($expected) < self::MIN_TOKEN_LENGTH) {
            return response()->json([
                'message' => 'El token del agente de impresión no está configurado en el servidor.',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $provided = (string) $request->bearerToken();

        if ($provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json([
                'message' => 'Token del agente de impresión inválido.',
            ], Response::HTTP_UNAUTHORIZED, ['WWW-Authenticate' => 'Bearer']);
        }

        if (! RemotePrintQueue::enabled()) {
            return response()->json([
                'message' => 'La impresión remota está desactivada.',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $next($request);
    }
}
