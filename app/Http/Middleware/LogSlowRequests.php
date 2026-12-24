<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Anota en storage/logs/lentas-*.log las peticiones lentas, con muchas consultas o con
 * error 5xx, separando tiempo total, procesador y base para saber dónde se fue el tiempo.
 * No guarda datos de formularios ni valores de las consultas.
 */
class LogSlowRequests
{
    private const SLOW_MS = 2000;

    private const MANY_QUERIES = 200;

    private int $queries = 0;

    private float $dbMs = 0;

    private float $startedAt = 0;

    private float $cpuAtStart = 0;

    public function handle(Request $request, Closure $next): Response
    {
        $this->queries = 0;
        $this->dbMs = 0;
        $this->startedAt = (float) $request->server('REQUEST_TIME_FLOAT', microtime(true));
        $this->cpuAtStart = $this->cpuMs();

        DB::listen(function ($query): void {
            $this->queries++;
            $this->dbMs += $query->time;
        });

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $totalMs = (microtime(true) - $this->startedAt) * 1000;

        if ($totalMs < self::SLOW_MS && $this->queries < self::MANY_QUERIES && $response->getStatusCode() < 500) {
            return;
        }

        try {
            Log::channel('lentas')->warning('peticion', [
                'metodo' => $request->method(),
                'ruta' => $request->path(),
                'livewire' => $this->livewireCalls($request),
                'estado' => $response->getStatusCode(),
                'total_ms' => (int) $totalMs,
                'procesador_ms' => (int) ($this->cpuMs() - $this->cpuAtStart),
                'base_ms' => (int) $this->dbMs,
                'consultas' => $this->queries,
                'memoria_mb' => (int) (memory_get_peak_usage(true) / 1048576),
                'carga' => round(sys_getloadavg()[0] ?? 0, 2),
            ]);
        } catch (\Throwable) {
            // El diagnóstico nunca debe romper una petición.
        }
    }

    /** @return list<string> componente y métodos, sin parámetros */
    private function livewireCalls(Request $request): array
    {
        $components = $request->input('components');
        $calls = [];

        foreach (is_array($components) ? array_slice($components, 0, 5) : [] as $component) {
            $snapshot = json_decode((string) data_get($component, 'snapshot'), true);
            $methods = array_filter(array_column((array) data_get($component, 'calls', []), 'method'), 'is_string');
            $calls[] = mb_substr(data_get($snapshot, 'memo.name', '?').':'.implode(',', $methods), 0, 150);
        }

        return $calls;
    }

    private function cpuMs(): float
    {
        $usage = getrusage();

        return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000
            + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000;
    }
}
