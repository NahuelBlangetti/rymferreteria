<?php

namespace Tests\Unit;

use App\Support\ServerWatch;
use PHPUnit\Framework\TestCase;

class ServerWatchTest extends TestCase
{
    private const HEALTHY = [
        'web_status' => 200, 'web_ms' => 120, 'db_ms' => 2, 'load' => 0.4, 'cpus' => 1,
        'mem_available_pct' => 50, 'swap_free_pct' => 34, 'disk_used_pct' => 45, 'schedulers' => 0,
    ];

    public function test_healthy_sample_has_no_problems(): void
    {
        $this->assertSame([], ServerWatch::problems(self::HEALTHY));
    }

    public function test_detects_each_kind_of_outage(): void
    {
        $cases = [
            'web' => ['web_status' => 504],
            'base' => ['db_ms' => null],
            'memoria' => ['mem_available_pct' => 5, 'swap_free_pct' => 3],
            'procesador' => ['load' => 9.0],
            'disco' => ['disk_used_pct' => 93],
            'tareas' => ['schedulers' => 14],
        ];

        foreach ($cases as $problem => $change) {
            $this->assertSame([$problem], array_keys(ServerWatch::problems([...self::HEALTHY, ...$change])));
        }

        $this->assertArrayHasKey('web', ServerWatch::problems([...self::HEALTHY, 'web_ms' => 6000]));
    }

    public function test_notifies_once_reminds_and_reports_recovery(): void
    {
        $down = ['web' => 'caído'];
        $events = [];
        $state = [];

        foreach ([[0, $down], [60, $down], [120, $down], [180, $down + ['base' => 'x']], [240, $down + ['base' => 'x']], [2040, $down], [2100, []]] as [$now, $problems]) {
            ['state' => $state, 'event' => $events[]] = ServerWatch::advance($state, $problems, $now);
        }

        $this->assertSame([null, 'inicio', null, null, 'agravado', 'sigue', 'fin'], $events);
        $this->assertSame(60, $state['since']);
    }

    public function test_an_isolated_failure_does_not_notify(): void
    {
        $first = ServerWatch::advance([], ['web' => 'caído'], 0);
        $second = ServerWatch::advance($first['state'], [], 60);
        $third = ServerWatch::advance($second['state'], ['web' => 'caído'], 120);

        $this->assertSame([null, null, null], [$first['event'], $second['event'], $third['event']]);
    }

    public function test_closes_stacked_schedulers_within_the_limits(): void
    {
        $stacked = [...self::HEALTHY, 'schedulers' => 14, 'stale_schedulers' => 9];
        $state = [];
        $actions = [];
        $exhausted = [];

        // Una medición por minuto durante una hora con el problema siempre presente.
        for ($minute = 0; $minute < 60; $minute++) {
            $result = ServerWatch::repair($state, $stacked, 1_000_000 + $minute * 60, false);
            $state = $result['state'];
            if ($result['action'] !== null) {
                $actions[$minute] = $result['action'];
            }
            if ($result['exhausted']) {
                $exhausted[] = $minute;
            }
        }

        $this->assertSame([1 => 'cerrar_tareas', 16 => 'cerrar_tareas', 31 => 'cerrar_tareas'], $actions);
        $this->assertSame([32], $exhausted);
    }

    public function test_php_reload_is_off_by_default_and_ignores_app_or_database_errors(): void
    {
        $third = function (array $change, bool $enabled): ?string {
            $state = [];
            foreach ([0, 60, 120] as $now) {
                ['state' => $state, 'action' => $action] = ServerWatch::repair(
                    $state, [...self::HEALTHY, 'stale_schedulers' => 0, ...$change], $now, $enabled,
                );
            }

            return $action;
        };

        $this->assertSame('recargar_php', $third(['web_status' => 504], true));
        $this->assertNull($third(['web_status' => 504], false));
        $this->assertNull($third(['web_status' => 500], true));
        $this->assertNull($third(['web_status' => 503], true));
        $this->assertNull($third(['web_status' => 504, 'db_ms' => null], true));
    }

    public function test_only_old_schedulers_and_their_children_are_closed(): void
    {
        $process = fn (int $ppid, int $age, string $command): array => compact('ppid', 'age', 'command');

        $this->assertEqualsCanonicalizing([10, 11, 12], ServerWatch::staleSchedulers([
            12 => $process(11, 390, 'php8.2 artisan shifts:sync'),
            10 => $process(9, 400, '/usr/bin/php8.2 /home/forge/a/artisan schedule:run'),
            11 => $process(10, 395, 'sh -c php8.2 artisan shifts:sync'),
            20 => $process(9, 60, 'php /home/forge/b/artisan schedule:run'),
            21 => $process(1, 90000, 'php8.2 /home/forge/c/artisan queue:work database'),
            22 => $process(1, 90000, 'php-fpm: pool www'),
            23 => $process(1, 90000, 'grep artisan schedule:run'),
        ]));
    }

    public function test_counts_recent_failures_by_site_and_store(): void
    {
        $line = fn (string $time, string $server, string $uri): string => "2026/12/24 $time [error] 1#1: *1 upstream timed out, client: 1.1.1.1, server: $server, request: \"GET $uri HTTP/2.0\"";

        $this->assertSame(
            ['admin.linkiame.com (tienda CurmyStore)' => 2, 'rymferreteria.on-forge.com' => 1],
            ServerWatch::failuresBySite([
                $line('17:00:00', 'rymferreteria.on-forge.com', '/admin'),
                $line('17:22:00', 'rymferreteria.on-forge.com', '/admin'),
                $line('17:22:01', 'admin.linkiame.com', '/api/v1/websites/CurmyStore/products'),
                $line('17:22:02', 'admin.linkiame.com', '/api/v1/websites/CurmyStore'),
                'otra línea',
            ], strtotime('2026/12/24 17:20:00')),
        );
    }
}
