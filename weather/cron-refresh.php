<?php
declare(strict_types=1);

/**
 * Cron-обновление данных для городов, посещённых за последние 9 месяцев.
 * По умолчанию (без аргументов) — суточный прогон: прогнозы + хвост истории.
 *
 *   php cron-refresh.php            — прогнозы + хвост истории (cron, раз в сутки)
 *   php cron-refresh.php forecast   — только прогнозы
 *   php cron-refresh.php history    — только хвост истории
 */

define('WEATHER_APP', 1);
require __DIR__ . '/lib.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('404');
}

const VISITED_MONTHS = 9; // окно «посещённых городов», месяцев

$arg       = $argv[1] ?? '';
$doForecast = $arg === '' || $arg === 'forecast' || $arg === 'all';
$doHistory  = $arg === '' || $arg === 'history'  || $arg === 'all';
$mode      = $doForecast && $doHistory ? 'daily' : ($doForecast ? 'forecast' : 'history');

$cities = cities_visited(VISITED_MONTHS);
echo date('Y-m-d H:i:s'), " cron-refresh mode={$mode} cities=", count($cities), "\n";
if ($cities === []) {
    echo "нет посещённых городов — нечего обновлять\n";
    exit(0);
}

foreach ($cities as $c) {
    $name = (string) $c['name'];
    $lat  = (float) $c['lat'];
    $lon  = (float) $c['lon'];
    $sub  = (string) $c['sub'];
    $short = mb_substr($name, 0, 18, 'UTF-8');

    if ($doForecast) {
        try {
            $r = forecast_data($lat, $lon, true);
            $t = $r['payload']['current']['temperature_2m'] ?? null;
            printf(
                "  %-18s forecast ok (сейчас %s°C)%s\n",
                $short,
                $t === null ? '—' : (string) round((float) $t),
                $r['stale'] ? ' [STALE]' : ''
            );
        } catch (Throwable $ex) {
            printf("  %-18s forecast ERR: %s\n", $short, $ex->getMessage());
        }
    }
    if ($doHistory) {
        try {
            $r = ensure_history($lat, $lon, HIST_START, hist_tail_end(), false, false, $name, $sub);
            printf(
                "  %-18s history era5=%d tail=%d calls%s\n",
                $short,
                $r['calls'],
                $r['tail_calls'],
                $r['errors'] !== [] ? ' [ERRORS: ' . implode('; ', $r['errors']) . ']' : ''
            );
        } catch (Throwable $ex) {
            printf("  %-18s history ERR: %s\n", $short, $ex->getMessage());
        }
    }
    usleep(200000);
}
echo date('Y-m-d H:i:s'), " done\n";
