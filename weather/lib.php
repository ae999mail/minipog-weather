<?php
declare(strict_types=1);

/**
 * Общая библиотека сайта погоды: константы, база, HTTP, нормализация параметров,
 * локальное реляционное хранилище истории (weather_locations/observations/daily).
 */

if (!defined('WEATHER_APP')) {
    http_response_code(404);
    exit('404');
}

const GEO_TTL = 86400;        // кэш геокодинга, сек (24 ч)
const FC_TTL  = 900;          // кэш прогноза, сек (15 мин)
const HIST_DAYS = 10;         // глубина истории, лет
const HIST_START = '2010-01-01'; // фиксированное начало архива
const HIST_LAG_DAYS = 6;      // реанализ ERA5 отстаёт примерно на 5-6 суток
const GEO_URL = 'https://geocoding-api.open-meteo.com/v1/search';
const FC_URL  = 'https://api.open-meteo.com/v1/forecast';
const ARC_URL = 'https://archive-api.open-meteo.com/v1/archive';
const HFC_URL = 'https://historical-forecast-api.open-meteo.com/v1/forecast';

/** Граница реанализа ERA5: реанализ отстаёт примерно на HIST_LAG_DAYS суток. */
function hist_era5_end(): string
{
    return (new DateTimeImmutable('today'))->modify('-' . HIST_LAG_DAYS . ' days')->format('Y-m-d');
}

/** Последний полностью доступный день (хвост из архивных прогнозов — вчерашний день). */
function hist_tail_end(): string
{
    return (new DateTimeImmutable('today'))->modify('-1 day')->format('Y-m-d');
}

const POPULAR = [
    'Москва'          => [55.7558, 37.6173],
    'Санкт-Петербург' => [59.9391, 30.3159],
    'Екатеринбург'    => [56.8389, 60.6057],
    'Казань'          => [55.7903, 49.1341],
    'Нижний Новгород' => [56.3269, 44.0059],
    'Новосибирск'     => [55.0415, 82.9346],
    'Сочи'            => [43.5855, 39.7231],
    'Владивосток'     => [43.1155, 131.8855],
    'Калининград'     => [54.7104, 20.4515],
];

const MONTHS_RU = [
    1 => 'Январь', 2 => 'Февраль', 3 => 'Март', 4 => 'Апрель', 5 => 'Май', 6 => 'Июнь',
    7 => 'Июль', 8 => 'Август', 9 => 'Сентябрь', 10 => 'Октябрь', 11 => 'Ноябрь', 12 => 'Декабрь',
];

const WMO_TEXT = [
    0  => 'Ясно', 1  => 'Малооблачно', 2  => 'Переменная облачность', 3  => 'Пасмурно',
    45 => 'Туман', 48 => 'Туман с изморозью',
    51 => 'Слабая морось', 53 => 'Морось', 55 => 'Сильная морось',
    56 => 'Ледяная морось', 57 => 'Сильная ледяная морось',
    61 => 'Небольшой дождь', 63 => 'Дождь', 65 => 'Сильный дождь',
    66 => 'Ледяной дождь', 67 => 'Сильный ледяной дождь',
    71 => 'Небольшой снег', 73 => 'Снег', 75 => 'Сильный снег', 77 => 'Снежные зёрна',
    80 => 'Ливень', 81 => 'Ливень', 82 => 'Сильный ливень',
    85 => 'Небольшой снегопад', 86 => 'Сильный снегопад',
    95 => 'Гроза', 96 => 'Гроза с градом', 99 => 'Сильная гроза с градом',
];

const ICONS_DAY = [
    0 => '☀️', 1 => '🌤️', 2 => '⛅', 3 => '☁️', 45 => '🌫️', 48 => '🌫️',
    51 => '🌦️', 53 => '🌦️', 55 => '🌧️', 56 => '🌧️', 57 => '🌧️',
    61 => '🌦️', 63 => '🌧️', 65 => '🌧️', 66 => '🌧️', 67 => '🌧️',
    71 => '🌨️', 73 => '🌨️', 75 => '❄️', 77 => '❄️',
    80 => '🌦️', 81 => '🌧️', 82 => '⛈️', 85 => '🌨️', 86 => '❄️',
    95 => '⛈️', 96 => '⛈️', 99 => '⛈️',
];

/* ---------------------------------------------------------------- helpers */

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

/** Строка из GET: терпима к не-UTF-8 (cp1251 от Windows-клиентов), чистит управляющие символы. */
function clean_str(string $raw): string
{
    $s = trim($raw);
    if (!mb_check_encoding($s, 'UTF-8')) {
        $conv = @iconv('CP1251', 'UTF-8//IGNORE', $s);
        $s = ($conv === false || $conv === '') ? '' : $conv;
    }
    $s = preg_replace('/[\x00-\x1F\x7F]/u', '', $s) ?? '';
    return mb_substr($s, 0, 80);
}

function wmo_icon(int $code, bool $isDay): string
{
    $i = ICONS_DAY[$code] ?? '🌡️';
    if (!$isDay) {
        if ($code === 0 || $code === 1) { $i = '🌙'; }
        elseif ($code === 2) { $i = '☁️'; }
    }
    return $i;
}

function wmo_text(int $code): string
{
    return WMO_TEXT[$code] ?? 'Неблагоприятные условия';
}

function compass(float $deg): string
{
    $dir = ['С', 'СВ', 'В', 'ЮВ', 'Ю', 'ЮЗ', 'З', 'СЗ'];
    return $dir[(int) round($deg / 45) % 8];
}

function weekday_short(string $ymd): string
{
    $d = ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'];
    return $d[(int) date('N', strtotime($ymd)) - 1];
}

/** Навигация «Погода / История» между разделами одного города. */
function tabs_nav(string $active, array $q): string
{
    $qs = http_build_query($q);
    $suffix = $qs !== '' ? '?' . e($qs) : '';
    return '<nav class="tabs">'
        . '<a' . ($active === 'now' ? ' class="active"' : '') . ' href="/' . $suffix . '">Погода</a>'
        . '<a' . ($active === 'hist' ? ' class="active"' : '') . ' href="/history/' . $suffix . '">История</a>'
        . '</nav>';
}

/* ---------------------------------------------------------------------- база */

function cfg(): array
{
    static $c = null;
    return $c ??= require __DIR__ . '/secrets.php';
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = cfg();
        $pdo = new PDO(
            'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=pa_deploy;charset=utf8mb4',
            $c['user'],
            $c['pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }
    return $pdo;
}

function ensure_tables(): void
{
    static $done = false;
    if ($done) { return; }
    db()->exec(
        'CREATE TABLE IF NOT EXISTS weather_geo_cache (
            q_hash     CHAR(64) PRIMARY KEY,
            q          VARCHAR(128) NOT NULL,
            response   MEDIUMTEXT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    db()->exec(
        'CREATE TABLE IF NOT EXISTS weather_fc_cache (
            loc_hash   CHAR(32) PRIMARY KEY,
            payload    MEDIUMTEXT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    db()->exec(
        'CREATE TABLE IF NOT EXISTS weather_locations (
            id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
            loc_hash   CHAR(32) NOT NULL UNIQUE,
            lat        DECIMAL(8,4) NOT NULL,
            lon        DECIMAL(8,4) NOT NULL,
            name       VARCHAR(128) NOT NULL DEFAULT "",
            sub        VARCHAR(128) NOT NULL DEFAULT "",
            timezone   VARCHAR(64) NOT NULL DEFAULT "",
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    db()->exec(
        'CREATE TABLE IF NOT EXISTS weather_observations (
            location_id INT UNSIGNED NOT NULL,
            obs_local   DATETIME NOT NULL,
            temp        DECIMAL(5,1) NULL,
            humidity    SMALLINT NULL,
            precip      DECIMAL(5,1) NULL,
            wind        DECIMAL(5,1) NULL,
            wind_dir    SMALLINT NULL,
            src         TINYINT NOT NULL DEFAULT 0,
            PRIMARY KEY (location_id, obs_local)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    db()->exec(
        'CREATE TABLE IF NOT EXISTS weather_daily (
            location_id INT UNSIGNED NOT NULL,
            obs_date    DATE NOT NULL,
            t_mean      DECIMAL(5,1) NULL,
            t_min       DECIMAL(5,1) NULL,
            t_max       DECIMAL(5,1) NULL,
            src         TINYINT NOT NULL DEFAULT 0,
            PRIMARY KEY (location_id, obs_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    db()->exec(
        'CREATE TABLE IF NOT EXISTS weather_visits (
            location_id INT UNSIGNED NOT NULL,
            visit_day   DATE NOT NULL,
            section     TINYINT NOT NULL DEFAULT 0,
            hits        INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (location_id, visit_day, section)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // миграция существующих таблиц: колонка источника (0=ERA5, 1=архивный прогноз)
    try { db()->exec('ALTER TABLE weather_observations ADD COLUMN src TINYINT NOT NULL DEFAULT 0 AFTER wind_dir'); } catch (Throwable) { /* уже есть */ }
    try { db()->exec('ALTER TABLE weather_daily ADD COLUMN src TINYINT NOT NULL DEFAULT 0 AFTER t_max'); } catch (Throwable) { /* уже есть */ }
    // миграция: часовой пояс города (IANA, например Europe/Samara)
    try { db()->exec('ALTER TABLE weather_locations ADD COLUMN timezone VARCHAR(64) NOT NULL DEFAULT "" AFTER sub'); } catch (Throwable) { /* уже есть */ }
    $done = true;
}

/* ------------------------------------------------------------------- данные */

function http_get_json(string $url): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT      => 'weather-site/1.0 (+https://zerocoder.aebra.ru/)',
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($body === false || $err !== '') {
        throw new RuntimeException('сервис недоступен' . ($err === '' ? '' : ": $err"));
    }
    if ($code !== 200) {
        throw new RuntimeException("сервис вернул HTTP $code");
    }
    $data = json_decode((string) $body, true, 64, JSON_THROW_ON_ERROR);
    return is_array($data) ? $data : throw new RuntimeException('некорректный ответ сервиса');
}

/** Поиск города: [name, latitude, longitude, admin1, country, ...] */
function geocode(string $rawQuery): array
{
    $q = trim(preg_replace('/\s+/u', ' ', $rawQuery) ?? '');
    if ($q === '' || mb_strlen($q) > 64) {
        throw new InvalidArgumentException('Название города пустое или слишком длинное.');
    }
    $pdo = db();
    $h   = hash('sha256', mb_strtolower($q) . ':ru');
    $st  = $pdo->prepare('SELECT response, created_at FROM weather_geo_cache WHERE q_hash = ?');
    $st->execute([$h]);
    if ($r = $st->fetch()) {
        if (time() - strtotime($r['created_at']) < GEO_TTL) {
            $d = json_decode($r['response'], true, 64, JSON_THROW_ON_ERROR);
            return is_array($d['results'] ?? null) ? $d['results'] : [];
        }
    }
    $data = http_get_json(GEO_URL . '?' . http_build_query([
        'name' => $q, 'count' => 8, 'language' => 'ru', 'format' => 'json',
    ]));
    $pdo->prepare(
        'INSERT INTO weather_geo_cache (q_hash, q, response) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE q = VALUES(q), response = VALUES(response), created_at = CURRENT_TIMESTAMP'
    )->execute([$h, $q, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    return is_array($data['results'] ?? null) ? $data['results'] : [];
}

/** Прогноз по координатам с кэшированием; при недоступности API отдаёт устаревший кэш. */
function forecast_data(float $lat, float $lon, bool $refresh): array
{
    $pdo = db();
    $lh  = md5(number_format($lat, 3, '.', '') . ':' . number_format($lon, 3, '.', ''));
    $st  = $pdo->prepare('SELECT payload, created_at FROM weather_fc_cache WHERE loc_hash = ?');
    $st->execute([$lh]);
    $cachedPayload = null;
    if ($r = $st->fetch()) {
        if (time() - strtotime($r['created_at']) < ($refresh ? 0 : FC_TTL)) {
            $data = json_decode($r['payload'], true, 64, JSON_THROW_ON_ERROR);
            save_location_timezone($lat, $lon, (string) ($data['timezone'] ?? ''));
            return ['payload' => $data, 'stale' => false];
        }
        $cachedPayload = $r['payload'];
    }
    try {
        $url = FC_URL . '?' . http_build_query([
            'latitude'        => round($lat, 4),
            'longitude'       => round($lon, 4),
            'current'         => 'temperature_2m,apparent_temperature,relative_humidity_2m,is_day,precipitation,weather_code,cloud_cover,pressure_msl,wind_speed_10m,wind_direction_10m',
            'daily'           => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_sum,precipitation_probability_max,wind_speed_10m_max,sunrise,sunset',
            'wind_speed_unit' => 'ms',
            'timezone'        => 'auto',
            'forecast_days'   => 7,
        ]);
        $data = http_get_json($url);
        $pdo->prepare(
            'INSERT INTO weather_fc_cache (loc_hash, payload) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE payload = VALUES(payload), created_at = CURRENT_TIMESTAMP'
        )->execute([$lh, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        save_location_timezone($lat, $lon, (string) ($data['timezone'] ?? ''));
        return ['payload' => $data, 'stale' => false];
    } catch (Throwable $ex) {
        if ($cachedPayload !== null) {
            $data = json_decode($cachedPayload, true, 64, JSON_THROW_ON_ERROR);
            save_location_timezone($lat, $lon, (string) ($data['timezone'] ?? ''));
            return [
                'payload' => $data,
                'stale'   => true,
                'reason'  => $ex->getMessage(),
            ];
        }
        throw $ex;
    }
}

/* ---------------------------------------------- история: локальное хранилище */

function loc_hash(float $lat, float $lon): string
{
    return md5(number_format($lat, 3, '.', '') . ':' . number_format($lon, 3, '.', ''));
}

/** Фиксация визита страницы города: без IP и персональных данных —
 * только город, день и раздел (0=погода, 1=история). Ошибка записи не ломает выдачу. */
function log_visit(int $locId, int $section = 0): void
{
    try {
        db()->prepare(
            'INSERT INTO weather_visits (location_id, visit_day, section, hits)
             VALUES (?, CURDATE(), ?, 1)
             ON DUPLICATE KEY UPDATE hits = hits + 1'
        )->execute([$locId, $section]);
    } catch (Throwable $ex) {
        error_log('[weather-visit] ' . $ex->getMessage());
    }
}

/** Города, посещённые за последние N месяцев (по умолчанию 9). */
function cities_visited(int $months = 9): array
{
    $st = db()->prepare(
        'SELECT l.id, l.name, l.sub, l.lat, l.lon,
                MIN(v.visit_day) first_day, MAX(v.visit_day) last_day,
                SUM(v.hits) AS total_hits,
                SUM(CASE WHEN v.section = 0 THEN v.hits ELSE 0 END) AS weather_hits,
                SUM(CASE WHEN v.section = 1 THEN v.hits ELSE 0 END) AS history_hits
         FROM weather_visits v
         JOIN weather_locations l ON l.id = v.location_id
         WHERE v.visit_day >= CURDATE() - INTERVAL ? MONTH
         GROUP BY l.id, l.name, l.sub, l.lat, l.lon
         ORDER BY MAX(v.visit_day) DESC'
    );
    $st->execute([$months]);
    return $st->fetchAll();
}

/** Находит или создаёт локацию, возвращает id; имя и часовой пояс обновляются, если появились. */
function ensure_location(float $lat, float $lon, string $name = '', string $sub = '', string $tz = ''): int
{
    $pdo = db();
    $h = loc_hash($lat, $lon);
    $st = $pdo->prepare('SELECT id, name, timezone FROM weather_locations WHERE loc_hash = ? FOR UPDATE');
    $st->execute([$h]);
    if ($r = $st->fetch()) {
        $sets = [];
        $params = [];
        if ($name !== '' && ($r['name'] === '' || $r['name'] === null)) {
            $sets[] = 'name = ?'; $params[] = $name;
            $sets[] = 'sub = ?';  $params[] = $sub;
        }
        if (valid_timezone($tz) && (string) $r['timezone'] !== $tz) {
            $sets[] = 'timezone = ?'; $params[] = $tz;
        }
        if ($sets !== []) {
            $params[] = (int) $r['id'];
            $pdo->prepare('UPDATE weather_locations SET ' . implode(', ', $sets) . ' WHERE id = ?')
                ->execute($params);
        }
        return (int) $r['id'];
    }
    $pdo->prepare('INSERT IGNORE INTO weather_locations (loc_hash, lat, lon, name, sub, timezone) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$h, round($lat, 4), round($lon, 4), $name, $sub, valid_timezone($tz) ? $tz : '']);
    $st->execute([$h]);
    return (int) ($st->fetchColumn() ?: 0);
}

/** Сохраняет часовой пояс города (IANA), полученный из ответа погодного API. */
function save_location_timezone(float $lat, float $lon, string $tz): void
{
    if (!valid_timezone($tz)) { return; }
    try {
        db()->prepare('UPDATE weather_locations SET timezone = ? WHERE loc_hash = ? AND timezone <> ?')
            ->execute([$tz, loc_hash($lat, $lon), $tz]);
    } catch (Throwable $ex) {
        error_log('[weather-tz] ' . $ex->getMessage());
    }
}

/** Проверка IANA-идентификатора часового пояса. */
function valid_timezone(string $tz): bool
{
    if ($tz === '' || strlen($tz) > 64) { return false; }
    try {
        new DateTimeZone($tz);
        return true;
    } catch (Throwable) {
        return false;
    }
}

/** Дни, полностью покрытые реанализом ERA5 (src=0 при !$any), с ≥4 замерами. */
function covered_obs(int $locId, string $sd, string $ed, bool $any = false): array
{
    $sql = 'SELECT DATE(obs_local) d, COUNT(*) c FROM weather_observations'
        . ' WHERE location_id = ? AND obs_local >= ? AND obs_local < ? + INTERVAL 1 DAY';
    $params = [$locId, $sd . ' 00:00:00', $ed];
    if (!$any) {
        $sql .= ' AND src = 0';
    }
    $sql .= ' GROUP BY DATE(obs_local) HAVING c >= 4';
    $st = db()->prepare($sql);
    $st->execute($params);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $out[(string) $row['d']] = (int) $row['c'];
    }
    return $out;
}

/** Дни с суточным агрегатом (src=0 — только ERA5; $any — любой источник). */
function covered_daily(int $locId, string $sd, string $ed, bool $any = false): array
{
    $sql = 'SELECT obs_date d FROM weather_daily WHERE location_id = ? AND obs_date BETWEEN ? AND ?';
    $params = [$locId, $sd, $ed];
    if (!$any) {
        $sql .= ' AND src = 0';
    }
    $st = db()->prepare($sql);
    $st->execute($params);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $out[(string) $row['d']] = 1;
    }
    return $out;
}

/** Непрерывные пропуски в покрытии: [[начало, конец], ...]; если их много — один общий пропуск. */
function missing_ranges(array $covered, string $sd, string $ed): array
{
    $gaps = [];
    $day = new DateTimeImmutable($sd);
    $end = new DateTimeImmutable($ed);
    while ($day <= $end) {
        $d = $day->format('Y-m-d');
        if (isset($covered[$d])) {
            $day = $day->modify('+1 day');
            continue;
        }
        $start = $d;
        $last = $d;
        while (true) {
            $day = $day->modify('+1 day');
            if ($day > $end || isset($covered[$day->format('Y-m-d')])) {
                break;
            }
            $last = $day->format('Y-m-d');
        }
        $gaps[] = [$start, $last];
    }
    if (count($gaps) > 3) {
        $gaps = [[$sd, $ed]];
    }
    return $gaps;
}

/** Складывает замеры 00/06/12/18 и суточные агрегаты; $src: 0=ERA5, 1=архивный прогноз.
 * Строки, где все значения NULL, не сохраняются (чтобы их можно было добрать позже). */
function store_archive_chunk(int $locId, array $resp, int $src = 0): void
{
    $pdo = db();
    $H = $resp['hourly'] ?? [];
    if (is_array($H['time'] ?? null)) {
        $rows = [];
        $params = [];
        foreach ($H['time'] as $i => $t) {
            if (((int) substr((string) $t, 11, 2)) % 6 !== 0) { continue; }
            $temp = $H['temperature_2m'][$i]      ?? null;
            $hum  = $H['relative_humidity_2m'][$i] ?? null;
            $prc  = $H['precipitation'][$i]        ?? null;
            $wnd  = $H['wind_speed_10m'][$i]       ?? null;
            $wdr  = $H['wind_direction_10m'][$i]   ?? null;
            if ($temp === null && $hum === null && $prc === null && $wnd === null) { continue; }
            $rows[] = '(?, ?, ?, ?, ?, ?, ?, ?)';
            array_push(
                $params,
                $locId,
                str_replace('T', ' ', (string) $t) . ':00',
                $temp, $hum, $prc, $wnd, $wdr,
                $src
            );
        }
        if ($rows !== []) {
            $pdo->prepare(
                'INSERT INTO weather_observations (location_id, obs_local, temp, humidity, precip, wind, wind_dir, src)
                 VALUES ' . implode(',', $rows) . '
                 ON DUPLICATE KEY UPDATE temp = VALUES(temp), humidity = VALUES(humidity),
                 precip = VALUES(precip), wind = VALUES(wind), wind_dir = VALUES(wind_dir), src = VALUES(src)'
            )->execute($params);
        }
    }
    $D = $resp['daily'] ?? [];
    if (is_array($D['time'] ?? null)) {
        $rows = [];
        $params = [];
        foreach ($D['time'] as $i => $ymd) {
            $mean = $D['temperature_2m_mean'][$i] ?? null;
            $min  = $D['temperature_2m_min'][$i]  ?? null;
            $max  = $D['temperature_2m_max'][$i]  ?? null;
            if ($mean === null && $min === null && $max === null) { continue; }
            $rows[] = '(?, ?, ?, ?, ?, ?)';
            array_push($params, $locId, (string) $ymd, $mean, $min, $max, $src);
        }
        if ($rows !== []) {
            $pdo->prepare(
                'INSERT INTO weather_daily (location_id, obs_date, t_mean, t_min, t_max, src)
                 VALUES ' . implode(',', $rows) . '
                 ON DUPLICATE KEY UPDATE t_mean = VALUES(t_mean), t_min = VALUES(t_min), t_max = VALUES(t_max), src = VALUES(src)'
            )->execute($params);
        }
    }
}

/** URL запроса к archive (ERA5) или historical-forecast (архивные прогнозы).
 * У архивных прогнозов нет суточного mean — mean придёт позже с ERA5. */
function arc_url(float $lat, float $lon, string $g1, string $g2, bool $withHourly, string $base): string
{
    $q = [
        'latitude'   => round($lat, 4),
        'longitude'  => round($lon, 4),
        'start_date' => $g1,
        'end_date'   => $g2,
        'daily'      => $base === HFC_URL
            ? 'temperature_2m_min,temperature_2m_max'
            : 'temperature_2m_mean,temperature_2m_min,temperature_2m_max',
        'timezone'   => 'auto',
    ];
    if ($withHourly) {
        $q['hourly'] = 'temperature_2m,relative_humidity_2m,precipitation,wind_speed_10m,wind_direction_10m';
    }
    return $base . '?' . http_build_query($q);
}

/** Добирает недостающие даты. Проход 1: ERA5 до hist_era5_end() (покрытие по src=0).
 * Проход 2: хвост после границы реанализа — из архивных прогнозов (покрытие по любым строкам).
 * Возвращает ['loc_id' => int, 'errors' => string[], 'calls' => int, 'tail_calls' => int]. */
function ensure_history(float $lat, float $lon, string $sd, string $ed, bool $withHourly, bool $refresh, string $name = '', string $sub = ''): array
{
    $locId = ensure_location($lat, $lon, $name, $sub);
    $era5End = hist_era5_end();
    $tailTo  = min($ed, hist_tail_end());
    $era5To  = min($ed, $era5End);
    $errors = [];
    $calls = 0;
    $tailCalls = 0;

    if ($era5To >= $sd) {
        $covered = $withHourly
            ? covered_obs($locId, $sd, $era5To, false)
            : covered_daily($locId, $sd, $era5To, false);
        $gaps = $refresh ? [[$sd, $era5To]] : missing_ranges($covered, $sd, $era5To);
        foreach ($gaps as [$g1, $g2]) {
            try {
                $resp = http_get_json(arc_url($lat, $lon, $g1, $g2, $withHourly, ARC_URL));
                store_archive_chunk($locId, $resp, 0);
                $calls++;
            } catch (Throwable $ex) {
                error_log('[weather-history] ' . $ex->getMessage());
                $errors[] = $ex->getMessage();
            }
            usleep(250000);
        }
    }

    $tailFrom = date('Y-m-d', strtotime($era5End . ' +1 day'));
    if ($tailFrom < $sd) { $tailFrom = $sd; }
    if ($tailFrom <= $tailTo) {
        $coveredAny = $withHourly
            ? covered_obs($locId, $tailFrom, $tailTo, true)
            : covered_daily($locId, $tailFrom, $tailTo, true);
        $gaps = $refresh ? [[$tailFrom, $tailTo]] : missing_ranges($coveredAny, $tailFrom, $tailTo);
        foreach ($gaps as [$g1, $g2]) {
            try {
                $resp = http_get_json(arc_url($lat, $lon, $g1, $g2, $withHourly, HFC_URL));
                store_archive_chunk($locId, $resp, 1);
                $tailCalls++;
            } catch (Throwable $ex) {
                error_log('[weather-history] tail: ' . $ex->getMessage());
                $errors[] = $ex->getMessage();
            }
            usleep(250000);
        }
    }
    return ['loc_id' => $locId, 'errors' => $errors, 'calls' => $calls, 'tail_calls' => $tailCalls];
}

/** Карта замеров: [Y-m-d => ['0'|'6'|'12'|'18' => ['t','h','p','w']]]. */
function obs_map(int $locId, string $sd, string $ed): array
{
    $st = db()->prepare(
        'SELECT obs_local, temp, humidity, precip, wind FROM weather_observations
         WHERE location_id = ? AND obs_local >= ? AND obs_local < ? + INTERVAL 1 DAY
         ORDER BY obs_local'
    );
    $st->execute([$locId, $sd . ' 00:00:00', $ed]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $ymd = substr((string) $row['obs_local'], 0, 10);
        $hh  = (string) (int) substr((string) $row['obs_local'], 11, 2);
        $out[$ymd][$hh] = [
            't' => $row['temp'] !== null ? (float) $row['temp'] : null,
            'h' => $row['humidity'] !== null ? (int) $row['humidity'] : null,
            'p' => $row['precip'] !== null ? (float) $row['precip'] : null,
            'w' => $row['wind'] !== null ? (float) $row['wind'] : null,
        ];
    }
    return $out;
}

/** Карта суточных агрегатов: [Y-m-d => ['min','mean','max']]. */
function daily_map(int $locId, string $sd, string $ed): array
{
    $st = db()->prepare(
        'SELECT obs_date, t_mean, t_min, t_max FROM weather_daily
         WHERE location_id = ? AND obs_date BETWEEN ? AND ? ORDER BY obs_date'
    );
    $st->execute([$locId, $sd, $ed]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $out[(string) $row['obs_date']] = [
            'min'  => $row['t_min'] !== null ? (float) $row['t_min'] : null,
            'mean' => $row['t_mean'] !== null ? (float) $row['t_mean'] : null,
            'max'  => $row['t_max'] !== null ? (float) $row['t_max'] : null,
        ];
    }
    return $out;
}

/** История за [sd..ed]: замеры 00/06/12/18 + суточные агрегаты; API вызывается только по пропускам.
 * Возвращает ['days' => ..., 'stats' => ..., 'partial' => bool]. */
function history_data(float $lat, float $lon, string $sd, string $ed, bool $refresh, string $name = '', string $sub = ''): array
{
    $r = ensure_history($lat, $lon, $sd, $ed, true, $refresh, $name, $sub);
    return [
        'days'    => obs_map($r['loc_id'], $sd, $ed),
        'stats'   => daily_map($r['loc_id'], $sd, $ed),
        'partial' => $r['errors'] !== [],
        'tail'    => $r['tail_calls'],
    ];
}

/** Суточные агрегаты за [sd..ed] (с добором недостающих): [Y-m-d => ['min','mean','max']]. */
function history_stats(float $lat, float $lon, string $sd, string $ed, bool $refresh, string $name = '', string $sub = ''): array
{
    $r = ensure_history($lat, $lon, $sd, $ed, false, $refresh, $name, $sub);
    return daily_map($r['loc_id'], $sd, $ed);
}

/** Мин / средняя / макс температуры за период по суточным агрегатам. */
function period_summary(array $stats, string $sd, string $ed): array
{
    $min = null; $max = null; $sum = 0.0; $n = 0;
    foreach ($stats as $ymd => $s) {
        if ($ymd < $sd || $ymd > $ed) { continue; }
        foreach (['min', 'mean', 'max'] as $k) {
            $v = $s[$k] ?? null;
            if ($v === null) { continue; }
            $v = (float) $v;
            if ($k === 'min'  && ($min === null || $v < $min)) { $min = $v; }
            if ($k === 'max'  && ($max === null || $v > $max)) { $max = $v; }
            if ($k === 'mean') { $sum += $v; $n++; }
        }
    }
    return ['min' => $min, 'avg' => $n > 0 ? $sum / $n : null, 'max' => $max];
}

/** Легенда графика (цвета = цвета сводок в таблицах). */
function chart_legend(): string
{
    return '<p class="swrow"><span><span class="sw sw-min"></span>минимум °C</span>'
        . '<span><span class="sw sw-avg"></span>средняя °C</span>'
        . '<span><span class="sw sw-max"></span>максимум °C</span></p>';
}

/** Сплайн-график (Catmull-Rom → кубические Безье) минимум/средняя/максимум температуры.
 * Пропуски данных дают разрывы линий. Возвращает CSS-совместимый inline-SVG или '' . */
function svg_temp_chart(string $xTitle, array $labels, array $min, array $avg, array $max): string
{
    $n = count($labels);
    if ($n < 2) { return ''; }
    $vals = [];
    foreach ([$min, $avg, $max] as $arr) {
        foreach ($arr as $v) {
            if (is_numeric($v ?? null)) { $vals[] = (float) $v; }
        }
    }
    if (count($vals) < 2) { return ''; }

    $lo = floor(min($vals) / 5) * 5;
    $hi = ceil(max($vals) / 5) * 5;
    if ($hi - $lo < 10) { $hi = $lo + 10; }

    $W = 960; $H = 400; $L = 46; $R = 14; $T = 18; $B = 48;
    $plotH = $H - $T - $B;
    $plotW = $W - $L - $R;

    $xOf = static function (int $i) use ($L, $plotW, $n): float {
        return $L + $i * ($plotW / max($n - 1, 1));
    };
    $yOf = static function (float $v) use ($T, $hi, $lo, $plotH): float {
        return $T + ($hi - $v) / ($hi - $lo) * $plotH;
    };

    $grid = '';
    for ($gv = (float) $lo; $gv <= $hi + 0.01; $gv += 5) {
        $yy = round($yOf($gv), 1);
        $grid .= '<line x1="' . $L . '" y1="' . $yy . '" x2="' . ($W - $R) . '" y2="' . $yy . '" stroke="#eef1f5"/>'
            . '<text x="' . ($L - 6) . '" y="' . $yy . '" font-size="11" fill="#6b7280" text-anchor="end" dominant-baseline="middle">' . round($gv) . '</text>';
    }
    if ($lo < 0 && $hi > 0) {
        $zy = round($yOf(0), 1);
        $grid .= '<line x1="' . $L . '" y1="' . $zy . '" x2="' . ($W - $R) . '" y2="' . $zy . '" stroke="#cbd5e1" stroke-width="1.4"/>';
    }

    $k = (int) ceil($n / 12);
    $xl = '';
    for ($i = 0; $i < $n; $i++) {
        if ($i % $k === 0 || $i === $n - 1) {
            $xl .= '<text x="' . round($xOf($i), 1) . '" y="' . ($H - $B + 20) . '" font-size="11" fill="#6b7280" text-anchor="middle">' . e((string) $labels[$i]) . '</text>';
        }
    }

    $spline = static function (array $run): string {
        $m = count($run);
        if ($m < 2) { return ''; }
        $last = $m - 1;
        $d = 'M ' . $run[0][0] . ' ' . $run[0][1];
        for ($i = 0; $i < $last; $i++) {
            $p0 = $run[max($i - 1, 0)];
            $p1 = $run[$i];
            $p2 = $run[$i + 1];
            $p3 = $run[min($i + 2, $last)];
            $d .= sprintf(' C %.1f %.1f %.1f %.1f %.1f %.1f',
                $p1[0] + ($p2[0] - $p0[0]) / 6, $p1[1] + ($p2[1] - $p0[1]) / 6,
                $p2[0] - ($p3[0] - $p1[0]) / 6, $p2[1] - ($p3[1] - $p1[1]) / 6,
                $p2[0], $p2[1]);
        }
        return $d;
    };

    $body = '';
    foreach ([['#1d4ed8', $min], ['#166534', $avg], ['#991b1b', $max]] as [$color, $arr]) {
        // непрерывные участки без пропусков данных
        $runs = [];
        $run = [];
        for ($i = 0; $i < $n; $i++) {
            $v = $arr[$i] ?? null;
            if (is_numeric($v)) {
                $run[] = [round($xOf($i), 1), round($yOf((float) $v), 1)];
            } elseif ($run !== []) {
                $runs[] = $run;
                $run = [];
            }
        }
        if ($run !== []) { $runs[] = $run; }

        $paths = '';
        $dots = '';
        foreach ($runs as $runPts) {
            if (count($runPts) >= 2) {
                $paths .= '<path d="' . $spline($runPts) . '" fill="none"/>';
            }
            foreach ($runPts as $pt) {
                $dots .= '<circle cx="' . $pt[0] . '" cy="' . $pt[1] . '" r="2.4"/>';
            }
        }
        if ($paths === '' && $dots === '') { continue; }
        $body .= '<g stroke="' . $color . '" stroke-width="2.4" stroke-linecap="round" fill="none">' . $paths . '</g>'
            . '<g fill="' . $color . '" stroke="none">' . $dots . '</g>';
    }

    return '<div class="chartbox"><svg viewBox="0 0 ' . $W . ' ' . $H . '" preserveAspectRatio="xMidYMid meet" role="img" aria-label="График температур">'
        . $grid
        . '<text x="' . ($W / 2) . '" y="' . ($H - 10) . '" font-size="12" fill="#6b7280" text-anchor="middle">' . e($xTitle) . '</text>'
        . $xl
        . $body
        . '</svg></div>';
}

/** Цветовой класс для значения температуры. */
function temp_class(?float $t): string
{
    if ($t === null) { return ''; }
    if ($t <= -20) { return ' t-c0'; }
    if ($t <= -5)  { return ' t-c1'; }
    if ($t < 0)    { return ' t-c2'; }
    if ($t < 15)   { return ''; }
    if ($t < 25)   { return ' t-c4'; }
    return ' t-c5';
}
