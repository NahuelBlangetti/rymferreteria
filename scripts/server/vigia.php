<?php

/**
 * Vigía del servidor: una medición por minuto, avisos a Discord y reparaciones acotadas.
 *
 * No carga Laravel a propósito: tiene que funcionar cuando la app está caída.
 * Cron (usuario forge):
 *   * * * * * flock -n /tmp/rym-vigia.lock timeout 170 php8.3 /home/forge/rymferreteria.on-forge.com/current/scripts/server/vigia.php
 *
 * Reparaciones (como máximo una cada 15 minutos y tres por día):
 *   - cierra las tareas programadas acumuladas que llevan más de 5 minutos;
 *   - recarga PHP-FPM si el sistema no responde, solo con VIGIA_RECARGAR_PHP=true en .env.
 *     Corta las peticiones en curso de todos los sitios de esa versión de PHP: usarla solo
 *     en un servidor exclusivo.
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
    if (preg_match('/^(APP_URL|DB_HOST|DB_PORT|DISCORD_WEBHOOK_URL|VIGIA_RECARGAR_PHP)=(.*)$/', trim($line), $match)) {
        $env[$match[1]] = trim($match[2], " \"'");
    }
}

/**
 * Procesos del usuario actual.
 *
 * @return array<int, array{ppid: int, age: int, start: int, command: string}>
 */
function ownProcesses(): array
{
    $uptime = (float) file_get_contents('/proc/uptime');
    $processes = [];

    foreach (glob('/proc/[0-9]*', GLOB_ONLYDIR) ?: [] as $dir) {
        $stat = @file_get_contents("$dir/stat");
        if (! $stat || @fileowner($dir) !== posix_geteuid()) {
            continue;
        }

        // El nombre va entre paréntesis y puede tener espacios: los campos se cuentan después.
        $fields = explode(' ', substr($stat, strrpos($stat, ')') + 2));
        $processes[(int) basename($dir)] = [
            'ppid' => (int) $fields[1],
            'age' => (int) ($uptime - $fields[19] / 100),
            'start' => (int) $fields[19],
            'command' => trim(str_replace("\0", ' ', (string) @file_get_contents("$dir/cmdline"))),
        ];
    }

    return $processes;
}

/** Cierra las tareas viejas y devuelve cuántos procesos terminó. */
function closeStaleSchedulers(): int
{
    $before = ownProcesses();
    $targets = array_diff(ServerWatch::staleSchedulers($before), [getmypid(), posix_getppid()]);
    $alive = function () use ($before, $targets): array {
        $now = ownProcesses();

        // Mismo PID y mismo inicio: nunca tocar un proceso nuevo que reutilizó el número.
        return array_filter($targets, fn (int $pid): bool => isset($now[$pid])
            && $now[$pid]['start'] === $before[$pid]['start']
            && $now[$pid]['command'] !== '');
    };

    foreach ($alive() as $pid) {
        posix_kill($pid, SIGTERM);
    }
    for ($i = 0; $i < 10 && $alive() !== []; $i++) {
        usleep(500000);
    }
    foreach ($alive() as $pid) {
        posix_kill($pid, SIGKILL);
    }
    usleep(300000);

    return count($targets) - count($alive());
}

function sendDiscord(string $url, string $title, string $text, int $color): bool
{
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['embeds' => [[
            'title' => $title,
            'description' => mb_substr($text, 0, 3500),
            'color' => $color,
        ]]], JSON_INVALID_UTF8_SUBSTITUTE),
    ]);
    curl_exec($curl);
    $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

    return $code >= 200 && $code < 300;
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
foreach (array_slice($top, (end($starts) ?: count($top)) + 1) as $line) {
    $column = preg_split('/\s+/', trim($line), 12);
    if (count($column) < 12) {
        continue;
    }

    $fpm += (int) str_starts_with($column[11], 'php-fpm: pool');

    if (count($processes) < 6 && (float) $column[8] > 0) {
        // Sin argumentos, que podrían incluir claves; de artisan, solo sitio y comando.
        $name = preg_match('~(?:/home/forge/([^/ ]+)\S*/)?artisan ([\w:-]+)~', $column[11], $match)
            ? trim("artisan {$match[2]} {$match[1]}")
            : (str_starts_with($column[11], 'php-fpm: pool') ? $column[11] : basename(explode(' ', $column[11])[0]));
        $processes[] = "$name {$column[8]}%";
    }
}

$own = ownProcesses();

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
    'schedulers' => count(array_filter($own, ServerWatch::isScheduler(...))),
    'stale_schedulers' => count(array_filter(
        $own,
        fn (array $p): bool => $p['age'] > ServerWatch::STALE_SCHEDULER_SECONDS && ServerWatch::isScheduler($p),
    )),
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
$webhook = $env['DISCORD_WEBHOOK_URL'] ?? '';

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

    $color = $result['event'] === 'fin' ? 0x57F287 : 0xED4245;

    if (! sendDiscord($webhook, $title, implode("\n", $text), $color)) {
        // No llegó: se conserva el estado anterior para reintentar en un minuto.
        $next = ['streaks' => $next['streaks']] + $state;
    } elseif ($result['event'] === 'fin') {
        $next = [];
    }
}

// --- Reparación ---
$repair = ServerWatch::repair(
    $state['repair'] ?? [],
    $sample,
    time(),
    filter_var($env['VIGIA_RECARGAR_PHP'] ?? false, FILTER_VALIDATE_BOOL),
);
$next['repair'] = $repair['state'];
$messages = $state['messages'] ?? [];

// Se guarda antes de actuar: si algo corta el script, el límite de intentos igual cuenta.
file_put_contents($stateFile, json_encode($next + ['messages' => $messages]), LOCK_EX);

if ($repair['action'] === 'cerrar_tareas') {
    $closed = closeStaleSchedulers();
    $left = count(array_filter(ownProcesses(), ServerWatch::isScheduler(...)));
    $worked = $left < ServerWatch::STACKED_SCHEDULERS;
    $messages[] = [
        $worked ? '🔧 RyM: reparación automática' : '⚠️ RyM: la reparación no alcanzó',
        "Había {$sample['schedulers']} tareas programadas acumuladas. Se cerraron {$closed} procesos con más de 5 minutos; quedan {$left} tareas."
            .($worked ? '' : "\nHace falta revisarlo."),
    ];
} elseif ($repair['action'] === 'recargar_php') {
    // El cron corre con la misma versión de PHP que el sitio.
    exec(sprintf('sudo -n /usr/sbin/service php%d.%d-fpm reload 2>&1', PHP_MAJOR_VERSION, PHP_MINOR_VERSION), $output, $exitCode);
    sleep(5);
    $curl = curl_init(rtrim($env['APP_URL'] ?? '', '/').'/up');
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12]);
    curl_exec($curl);
    $worked = $exitCode === 0 && curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200;
    $messages[] = [
        $worked ? '🔧 RyM: reparación automática' : '⚠️ RyM: la reparación no alcanzó',
        $worked ? 'El sistema no respondía. Se recargó PHP y volvió a responder.' : 'Se intentó recargar PHP y el sistema sigue sin responder. Hace falta revisarlo.',
    ];
}

if ($repair['exhausted']) {
    $messages[] = [
        '⚠️ RyM: sin más reparaciones automáticas',
        'Ya se hicieron '.ServerWatch::REPAIRS_PER_DAY.' en 24 horas y el problema volvió. Hace falta revisarlo.',
    ];
}

if ($repair['action'] !== null || $repair['exhausted']) {
    file_put_contents(
        $logs.'/vigia-'.date('Y-m-d').'.log',
        json_encode(['fecha' => date('c'), 'reparacion' => $repair['action'], 'resultado' => end($messages)[1]], JSON_UNESCAPED_UNICODE)."\n",
        FILE_APPEND,
    );
}

// Los que no lleguen se reintentan en la próxima medición.
$next['messages'] = array_slice(array_values(array_filter(
    $messages,
    fn (array $m): bool => ! sendDiscord($webhook, $m[0], $m[1], 0xFEE75C),
)), -5);

file_put_contents($stateFile, json_encode($next), LOCK_EX);
