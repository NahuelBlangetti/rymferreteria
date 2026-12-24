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

        if ($sample['schedulers'] >= 5) {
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
