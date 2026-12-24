<?php

namespace App\Support;

/**
 * Decide cuándo una medición del servidor es un problema y cuándo avisar.
 *
 * Lo usa scripts/server/vigia.php, que corre sin Laravel para poder registrar y
 * avisar aunque la app, la base o PHP-FPM estén caídos. No agregar dependencias.
 */
final class ServerWatch
{
    /** Mediciones seguidas con el mismo problema antes de avisar. */
    public const CONFIRMATIONS = 2;

    public const REMINDER_SECONDS = 1800;

    /** Tareas programadas simultáneas que se consideran acumuladas. */
    public const STACKED_SCHEDULERS = 5;

    /** Solo se cierran las que llevan más de este tiempo. */
    public const STALE_SCHEDULER_SECONDS = 300;

    public const REPAIR_INTERVAL_SECONDS = 900;

    public const REPAIRS_PER_DAY = 3;

    /**
     * @param  array<string, mixed>  $sample
     * @return array<string, string> problema => explicación
     */
    public static function problems(array $sample): array
    {
        $problems = [];

        if ($sample['web_status'] !== 200) {
            $problems['web'] = $sample['web_status'] === 0
                ? 'El sistema no responde'
                : "El sistema responde con error HTTP {$sample['web_status']}";
        } elseif ($sample['web_ms'] >= 5000) {
            $problems['web'] = sprintf('El sistema tarda %.1f s en responder', $sample['web_ms'] / 1000);
        }

        if ($sample['db_ms'] === null) {
            $problems['base'] = 'No se puede conectar a la base de datos';
        }

        if ($sample['mem_available_pct'] < 10 && $sample['swap_free_pct'] < 15) {
            $problems['memoria'] = "Memoria casi agotada (queda {$sample['mem_available_pct']}% y {$sample['swap_free_pct']}% de swap)";
        }

        if ($sample['load'] >= 4 * $sample['cpus']) {
            $problems['procesador'] = "Procesador saturado (carga {$sample['load']} con {$sample['cpus']} CPU)";
        }

        if ($sample['disk_used_pct'] >= 90) {
            $problems['disco'] = "Disco casi lleno ({$sample['disk_used_pct']}%)";
        }

        if ($sample['schedulers'] >= self::STACKED_SCHEDULERS) {
            $problems['tareas'] = "Hay {$sample['schedulers']} tareas programadas acumuladas";
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, string>  $problems
     * @return array{state: array<string, mixed>, event: ?string}
     */
    public static function advance(array $state, array $problems, int $now): array
    {
        $streaks = [];
        foreach (array_keys($problems) as $key) {
            $streaks[$key] = ($state['streaks'][$key] ?? 0) + 1;
        }

        $confirmed = array_keys(array_filter($streaks, fn (int $n): bool => $n >= self::CONFIRMATIONS));
        $known = $state['known'] ?? [];
        $since = $state['since'] ?? null;
        $event = null;

        if ($since === null && $confirmed !== []) {
            $event = 'inicio';
            $since = $now;
        } elseif ($since !== null && $problems === []) {
            $event = 'fin';
        } elseif ($since !== null && array_diff($confirmed, $known) !== []) {
            $event = 'agravado';
        } elseif ($since !== null && $now - ($state['notified_at'] ?? $now) >= self::REMINDER_SECONDS) {
            $event = 'sigue';
        }

        return [
            'state' => [
                'streaks' => $streaks,
                'known' => array_values(array_unique([...$known, ...$confirmed])),
                'since' => $since,
                'notified_at' => $event === null ? ($state['notified_at'] ?? null) : $now,
            ],
            'event' => $event,
        ];
    }

    /**
     * Elige la reparación automática, si corresponde y no se superaron los límites.
     *
     * @param  array<string, mixed>  $state  estado propio de las reparaciones
     * @param  array<string, mixed>  $sample
     * @return array{state: array<string, mixed>, action: ?string, exhausted: bool}
     */
    public static function repair(array $state, array $sample, int $now, bool $canReloadPhp): array
    {
        // Sin respuesta o cortado por nginx/Cloudflare. Un 500 es un error de la app y un 503
        // puede ser mantenimiento: recargar PHP no los arregla.
        $unresponsive = in_array($sample['web_status'], [0, 502, 504, 520, 522, 524], true)
            ? ($state['unresponsive'] ?? 0) + 1
            : 0;
        $stacked = $sample['schedulers'] >= self::STACKED_SCHEDULERS ? ($state['stacked'] ?? 0) + 1 : 0;
        $done = array_values(array_filter($state['done'] ?? [], fn (int $at): bool => $at > $now - 86400));

        $action = null;
        if ($stacked >= self::CONFIRMATIONS && $sample['stale_schedulers'] > 0) {
            $action = 'cerrar_tareas';
        } elseif ($canReloadPhp && $unresponsive >= 3 && $sample['db_ms'] !== null) {
            $action = 'recargar_php';
        }

        $exhausted = false;
        $exhaustedAt = $state['exhausted_at'] ?? null;
        if ($action !== null && count($done) >= self::REPAIRS_PER_DAY) {
            $exhausted = $exhaustedAt === null || $exhaustedAt <= $now - 86400;
            $exhaustedAt = $exhausted ? $now : $exhaustedAt;
            $action = null;
        } elseif ($action !== null && $done !== [] && $now - max($done) < self::REPAIR_INTERVAL_SECONDS) {
            $action = null;
        }

        if ($action !== null) {
            $done[] = $now;
        }

        return [
            'state' => [
                'unresponsive' => $unresponsive,
                'stacked' => $stacked,
                'done' => $done,
                'exhausted_at' => $exhaustedAt,
            ],
            'action' => $action,
            'exhausted' => $exhausted,
        ];
    }

    /** @param  array{command: string}  $process */
    public static function isScheduler(array $process): bool
    {
        return preg_match('~^\S*php[\d.]* (?:\S+ )*\S*artisan schedule:run(?: |$)~', $process['command']) === 1;
    }

    /**
     * Tareas programadas viejas junto con los procesos que lanzaron: cerrar solo la tarea
     * principal dejaría a sus hijos trabajando.
     *
     * @param  array<int, array{ppid: int, age: int, command: string}>  $processes  por PID
     * @return list<int>
     */
    public static function staleSchedulers(array $processes): array
    {
        $pids = [];
        foreach ($processes as $pid => $process) {
            if ($process['age'] > self::STALE_SCHEDULER_SECONDS && self::isScheduler($process)) {
                $pids[$pid] = $pid;
            }
        }

        do {
            $before = count($pids);
            foreach ($processes as $pid => $process) {
                if (isset($pids[$process['ppid']])) {
                    $pids[$pid] = $pid;
                }
            }
        } while (count($pids) > $before);

        return array_values($pids);
    }

    /**
     * Cuenta por sitio los fallos de PHP (502/504) que nginx anotó desde $from.
     *
     * @param  iterable<string>  $lines
     * @return array<string, int>
     */
    public static function failuresBySite(iterable $lines, int $from): array
    {
        $count = [];

        foreach ($lines as $line) {
            if (! str_contains($line, 'upstream')
                || ! preg_match('~^(\d{4}/\d\d/\d\d \d\d:\d\d:\d\d) .*?server: ([^,]+),~', $line, $match)
                || strtotime($match[1]) < $from) {
                continue;
            }

            $site = $match[2];
            // En la API de Linkiame interesa qué tienda genera el tráfico.
            if (preg_match('~/websites/([\w-]+)~', $line, $store)) {
                $site .= " (tienda {$store[1]})";
            }

            $count[$site] = ($count[$site] ?? 0) + 1;
        }

        arsort($count);

        return $count;
    }
}
