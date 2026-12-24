<?php

/**
 * Vigía del servidor: una medición por minuto y avisos a Discord.
 *
 * No carga Laravel a propósito: tiene que funcionar cuando la app está caída.
 * Cron (usuario forge):
 *   * * * * * flock -n /tmp/rym-vigia.lock timeout 50 php8.2 /home/forge/rymferreteria.on-forge.com/current/scripts/server/vigia.php
 *
 * Con --prueba muestra la medición en pantalla y no guarda ni avisa.
 * Los datos quedan en storage/logs/vigia-AAAA-MM-DD.log (un JSON por línea, hora UTC).
 */

use App\Support\ServerWatch;

require dirname(__DIR__, 2).'/app/Support/ServerWatch.php';

date_default_timezone_set('UTC');

$root = dirname(__DIR__, 2);
$dryRun = in_array('--prueba', $argv, true);

$env = [];
foreach (@file($root.'/.env', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    if (preg_match('/^(APP_URL|DB_HOST|DB_PORT|DISCORD_WEBHOOK_URL)=(.*)$/', trim($line), $match)) {
        $env[$match[1]] = trim($match[2], " \"'");
    }
}

// --- Medición ---
$curl = curl_init(rtrim($env['APP_URL'] ?? '', '/').'/up');
curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 12]);
curl_exec($curl);
$webStatus = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
$webMs = (int) (curl_getinfo($curl, CURLINFO_TOTAL_TIME) * 1000);

$start = microtime(true);
$socket = @fsockopen($env['DB_HOST'] ?? '', (int) ($env['DB_PORT'] ?? 3306), $errorCode, $errorMessage, 5);
$dbMs = $socket ? (int) ((microtime(true) - $start) * 1000) : null;
if ($socket) {
    fclose($socket);
}

preg_match_all('/^(\w+):\s+(\d+)/m', (string) file_get_contents('/proc/meminfo'), $match);
$mem = array_map('intval', array_combine($match[1], $match[2]));

$pressure = [];
foreach (['cpu', 'memory', 'io'] as $resource) {
    if (preg_match('/some avg10=[\d.]+ avg60=([\d.]+)/', (string) @file_get_contents("/proc/pressure/$resource"), $match)) {
        $pressure[$resource] = (float) $match[1];
    }
}

// CPU de los últimos segundos por proceso (ps mostraría el promedio de toda su vida).
exec('LC_ALL=C top -b -n 2 -d 1 -w 200 -c 2>/dev/null', $top);
$starts = array_keys(preg_grep('/^\s*PID\s/', $top));
$processes = [];
$fpm = 0;
$schedulers = 0;
foreach (array_slice($top, (end($starts) ?: count($top)) + 1) as $line) {
    $column = preg_split('/\s+/', trim($line), 12);
    if (count($column) < 12) {
        continue;
    }

    $fpm += (int) str_starts_with($column[11], 'php-fpm: pool');
    $schedulers += (int) preg_match('/^\S*php\S* .*artisan schedule:run/', $column[11]);

    if (count($processes) < 6 && (float) $column[8] > 0) {
        // Sin argumentos, que podrían incluir claves; de artisan, solo sitio y comando.
        $name = preg_match('~(?:/home/forge/([^/ ]+)\S*/)?artisan ([\w:-]+)~', $column[11], $match)
            ? trim("artisan {$match[2]} {$match[1]}")
            : (str_starts_with($column[11], 'php-fpm: pool') ? $column[11] : basename(explode(' ', $column[11])[0]));
        $processes[] = "$name {$column[8]}%";
    }
}

$sample = [
    'fecha' => date('c'),
    'web_status' => $webStatus,
    'web_ms' => $webMs,
    'db_ms' => $dbMs,
    'load' => round(sys_getloadavg()[0], 2),
    'cpus' => max(1, substr_count((string) file_get_contents('/proc/cpuinfo'), "processor\t")),
    'mem_available_pct' => (int) round(100 * $mem['MemAvailable'] / $mem['MemTotal']),
    'swap_free_pct' => $mem['SwapTotal'] > 0 ? (int) round(100 * $mem['SwapFree'] / $mem['SwapTotal']) : 0,
    'disk_used_pct' => (int) round(100 - 100 * disk_free_space('/') / disk_total_space('/')),
    'espera_pct' => $pressure,
    'php_workers' => $fpm,
    'schedulers' => $schedulers,
    'procesos' => $processes,
];

$problems = ServerWatch::problems($sample);

if ($problems !== []) {
    // Qué sitios están fallando: solo el final de cada log, para no sumar carga.
    $lines = [];
    foreach (glob('/var/log/nginx/*error.log') ?: [] as $file) {
        if (! is_readable($file) || filemtime($file) < time() - 300) {
            continue;
        }
        $tail = (string) file_get_contents($file, offset: max(0, filesize($file) - 262144));
        array_push($lines, ...explode("\n", $tail));
    }
    $sample['problemas'] = $problems;
    $sample['fallos_5min'] = array_slice(ServerWatch::failuresBySite($lines, time() - 300), 0, 8, true);
}

if ($dryRun) {
    echo json_encode($sample, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

// --- Registro ---
$logs = $root.'/storage/logs';
file_put_contents(
    $logs.'/vigia-'.date('Y-m-d').'.log',
    json_encode($sample, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n",
    FILE_APPEND,
);
foreach (glob($logs.'/vigia-*.log*') ?: [] as $file) {
    if (filemtime($file) < time() - 30 * 86400) {
        @unlink($file);
    }
}

// --- Aviso ---
$stateFile = $root.'/storage/framework/vigia.json';
$state = json_decode((string) @file_get_contents($stateFile), true) ?: [];
$result = ServerWatch::advance($state, $problems, time());
$next = $result['state'];

if ($result['event'] !== null) {
    $minutes = max(1, (int) round((time() - $next['since']) / 60));
    $title = [
        'inicio' => '🔴 RyM: problema en el servidor',
        'agravado' => '🔴 RyM: se sumó otro problema',
        'sigue' => "🟠 RyM: sigue el problema ({$minutes} min)",
        'fin' => "🟢 RyM: volvió a la normalidad ({$minutes} min)",
    ][$result['event']];

    $text = $problems === [] ? [] : array_map(fn (string $p): string => "• $p", array_values($problems));
    $text[] = sprintf(
        '**Respuesta:** %d ms · **Carga:** %s · **Memoria libre:** %d%% · **Swap libre:** %d%% · **PHP:** %d',
        $webMs, $sample['load'], $sample['mem_available_pct'], $sample['swap_free_pct'], $fpm,
    );
    if ($problems !== []) {
        $text[] = '**Usando procesador:** '.(implode(', ', $processes) ?: 'nada destacado');
        $failures = [];
        foreach ($sample['fallos_5min'] as $site => $count) {
            $failures[] = "$site: $count";
        }
        $text[] = '**Fallos por sitio (5 min):** '.(implode(', ', $failures) ?: 'ninguno');
    }

    $curl = curl_init($env['DISCORD_WEBHOOK_URL'] ?? '');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['embeds' => [[
            'title' => $title,
            'description' => mb_substr(implode("\n", $text), 0, 3500),
            'color' => $result['event'] === 'fin' ? 0x57F287 : 0xED4245,
        ]]], JSON_INVALID_UTF8_SUBSTITUTE),
    ]);
    curl_exec($curl);
    $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

    if ($code < 200 || $code >= 300) {
        // No llegó: se conserva el estado anterior para reintentar en un minuto.
        $next = ['streaks' => $next['streaks']] + $state;
    } elseif ($result['event'] === 'fin') {
        $next = [];
    }
}

file_put_contents($stateFile, json_encode($next), LOCK_EX);
