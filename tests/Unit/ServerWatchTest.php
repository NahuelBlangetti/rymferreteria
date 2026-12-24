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
