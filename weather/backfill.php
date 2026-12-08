<?php
declare(strict_types=1);

/**
 * Запашка локального хранилища истории (weather_observations / weather_daily)
 * для всех популярных городов, месяц за месяцем. Запуск: php backfill.php
 */

define('WEATHER_APP', 1);
require __DIR__ . '/lib.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('404');
}

$today      = new DateTimeImmutable('today');
$rangeStart = HIST_START;
$rangeEnd   = $today->modify('-' . HIST_LAG_DAYS . ' days')->format('Y-m-d');

echo "Backfill history {$rangeStart} .. {$rangeEnd}\n";
$t0 = microtime(true);
$calls = 0;
$errorsCount = 0;

foreach (POPULAR as $name => [$lat, $lon]) {
    $month = new DateTimeImmutable($rangeStart);
    $end   = new DateTimeImmutable($rangeEnd);
    while ($month->format('Y-m') <= $end->format('Y-m')) {
        $sd = max($rangeStart, $month->format('Y-m-01'));
        $ed = min($rangeEnd, $month->format('Y-m-t'));
        $r = ensure_history($lat, $lon, $sd, $ed, true, false, $name, 'Россия');
        $calls += $r['calls'];
        foreach ($r['errors'] as $msg) {
            $errorsCount++;
            echo "  ERR {$name} {$month->format('Y-m')}: {$msg}\n";
        }
        unset($r);
        $month = $month->modify('first day of next month');
    }
    echo "{$name}: OK\n";
    flush();
}

echo "DONE: cities=" . count(POPULAR) . ", api_calls={$calls}, errors={$errorsCount}, "
    . 'elapsed=' . round(microtime(true) - $t0, 1) . "s\n";

$stmt = db()->query(
    'SELECT l.name, COUNT(DISTINCT o.obs_local) samples, d.days
     FROM weather_locations l
     LEFT JOIN weather_observations o ON o.location_id = l.id
     LEFT JOIN (SELECT location_id, COUNT(*) days FROM weather_daily GROUP BY location_id) d ON d.location_id = l.id
     GROUP BY l.id, l.name, d.days ORDER BY l.id'
);
foreach ($stmt->fetchAll() as $row) {
    printf("  %-18s days=%s samples=%s\n", (string) $row['name'], (string) $row['days'], (string) $row['samples']);
}
