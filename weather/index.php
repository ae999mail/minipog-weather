<?php
declare(strict_types=1);

/**
 * Главная страница сайта погоды: поиск города, текущая погода, прогноз на 7 дней.
 * Общие функции — в lib.php.
 */

define('WEATHER_APP', 1);
require __DIR__ . '/lib.php';

/* -------------------------------------------------------------------- виды */

function page_html(string $title, string $body): string
{
    return '<!doctype html>' . "\n"
        . '<html lang="ru">' . "\n"
        . '<head>' . "\n"
        . '  <meta charset="utf-8">' . "\n"
        . '  <meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
        . '  <meta name="theme-color" content="#c0e7ef">' . "\n"
        . '  <title>' . e($title) . '</title>' . "\n"
        . '  <link rel="icon" href="/favicon.ico?v=4">' . "\n"
        . '  <link rel="stylesheet" href="/weather.css?v=3">' . "\n"
        . '</head>' . "\n"
        . '<body>' . "\n"
        . '<main class="wrap">' . "\n"
        . $body . "\n"
        . '<footer><a href="/about/">Личный сайт</a></footer>' . "\n"
        . '</main>' . "\n"
        . '<script src="/clock.js?v=2" defer></script>' . "\n"
        . '</body>' . "\n"
        . '</html>';
}

function search_block(string $value = ''): string
{
    $v = $value !== '' ? ' value="' . e($value) . '"' : '';
    return '<form class="search" action="/" method="get">' . "\n"
        . '  <input type="text" name="city" maxlength="64" placeholder="Например: Самара" aria-label="Город" autocomplete="off"' . $v . '>' . "\n"
        . '  <button class="btn" type="submit">Найти</button>' . "\n"
        . '</form>';
}

function popular_block(): string
{
    $out = '<h2>Популярные города</h2><ul class="chips">';
    foreach (POPULAR as $name => [$lat, $lon]) {
        $q = http_build_query(['lat' => $lat, 'lon' => $lon, 'name' => $name, 'sub' => 'Россия']);
        $out .= '<li><a href="/?' . e($q) . '">' . e($name) . '</a></li>';
    }
    return $out . '</ul>';
}

function results_block(array $results, string $query): string
{
    $items = '';
    foreach ($results as $r) {
        $parts = array_filter([(string) ($r['admin1'] ?? ''), (string) ($r['country'] ?? '')]);
        $sub   = implode(', ', $parts);
        $q     = http_build_query([
            'lat'  => round((float) ($r['latitude'] ?? 0), 4),
            'lon'  => round((float) ($r['longitude'] ?? 0), 4),
            'name' => (string) ($r['name'] ?? ''),
            'sub'  => $sub,
        ]);
        $label  = e((string) ($r['name'] ?? ''));
        $label .= $sub !== '' ? '<span class="msub"> — ' . e($sub) . '</span>' : '';
        $items .= '<li><a href="/?' . e($q) . '">' . $label . '</a></li>';
    }
    return '<h2>Уточните город · «' . e($query) . '»</h2>'
        . '<ul class="results">' . $items . '</ul>';
}

function forecast_block(array $f, string $name, string $sub, bool $stale, array $q): string
{
    $tzRaw = (string) ($f['timezone'] ?? '');
    $tz    = valid_timezone($tzRaw) ? $tzRaw : '';
    $off   = (int) ($f['utc_offset_seconds'] ?? 0);
    date_default_timezone_set($tz !== '' ? $tz : 'UTC');
    $cur = $f['current'];
    $d   = $f['daily'];

    $code  = (int) $cur['weather_code'];
    $isDay = ((int) $cur['is_day']) === 1;
    $icon  = wmo_icon($code, $isDay);
    $desc  = wmo_text($code);
    $temp  = round((float) $cur['temperature_2m']);
    $app   = round((float) $cur['apparent_temperature']);
    $wind  = sprintf('%.1f м/с, %s', (float) $cur['wind_speed_10m'], compass((float) $cur['wind_direction_10m']));
    $hum   = (int) $cur['relative_humidity_2m'];
    $prep  = sprintf('%.1f', (float) $cur['precipitation']);
    $cloud = (int) $cur['cloud_cover'];
    $pres  = round((float) $cur['pressure_msl']);
    // Текущее время считаем по часам сервера в поясе города, дальше его локально
    // пересчитывает браузер по часам компьютера (раз в 2 секунды).
    $nowLocal = gmdate('H:i', time() + $off);
    if ($tz !== '') {
        try {
            $nowLocal = (new DateTimeImmutable('now', new DateTimeZone($tz)))->format('H:i');
        } catch (Throwable) {
            // оставляем расчёт по смещению UTC
        }
    }
    $clock = '<span class="localtime" data-offset="' . $off . '"'
        . ($tz !== '' ? ' data-tz="' . e($tz) . '"' : '')
        . ' title="Часовой пояс: ' . e($tz !== '' ? $tz : 'UTC' . sprintf('%+d', $off)) . '">'
        . e($nowLocal) . '</span>';

    $sunrise = substr((string) ($d['sunrise'][0] ?? ''), 11, 5);
    $sunset  = substr((string) ($d['sunset'][0] ?? ''), 11, 5);

    $cards = '';
    $times = is_array($d['time'] ?? null) ? $d['time'] : [];
    foreach ($times as $i => $ymd) {
        $c2 = (int) $d['weather_code'][$i];
        $p  = (float) ($d['precipitation_sum'][$i] ?? 0);
        $pp = (int) round((float) ($d['precipitation_probability_max'][$i] ?? 0));
        $ws = sprintf('%.1f', (float) ($d['wind_speed_10m_max'][$i] ?? 0));
        $cards .= '<li class="day' . ($i === 0 ? ' today' : '') . '">'
            . '<div class="dname">' . weekday_short((string) $ymd) . '</div>'
            . '<div class="ddate">' . e(substr((string) $ymd, 8, 2) . '.' . substr((string) $ymd, 5, 2)) . '</div>'
            . '<div class="icon">' . wmo_icon($c2, true) . '</div>'
            . '<div class="dtxt">' . e(wmo_text($c2)) . '</div>'
            . '<div class="temp"><span class="tmax">' . round((float) $d['temperature_2m_max'][$i]) . '°</span> '
            . '<span class="tmin">' . round((float) $d['temperature_2m_min'][$i]) . '°</span></div>'
            . '<div class="pre">💧 ' . sprintf('%.1f мм', $p) . ($pp > 0 ? ' · ' . $pp . '%' : '') . '</div>'
            . '<div class="pre">🌬️ ' . $ws . ' м/с</div>'
            . '</li>';
    }

    $notice = $stale
        ? '<p class="notice">⚠️ Сервис погоды временно недоступен, показаны данные из кэша.</p>'
        : '';
    $tabs   = tabs_nav('now', $q);
    $subLine = $sub !== '' ? '<p class="sub">' . e($sub) . ' · местное время ' . $clock . '</p>'
                           : '<p class="sub">Местное время ' . $clock . '</p>';

    return '<p class="back"><a href="/">&larr; На главную</a></p>'
        . $notice
        . '<h1>Погода — ' . e($name) . '</h1>'
        . $subLine
        . $tabs
        . '<section class="current">'
        . '  <div class="icon">' . $icon . '</div>'
        . '  <div class="cbody">'
        . '    <div class="temp">' . $temp . '°C</div>'
        . '    <div class="desc">' . e($desc) . ', ощущается как ' . $app . '°C</div>'
        . '    <div class="sun">🌅 ' . e($sunrise) . ' · 🌇 ' . e($sunset) . '</div>'
        . '    <ul class="facts">'
        . '      <li>Ветер <strong>' . e($wind) . '</strong></li>'
        . '      <li>Влажность <strong>' . $hum . '%</strong></li>'
        . '      <li>Давление <strong>' . $pres . ' гПа</strong></li>'
        . '      <li>Осадки <strong>' . e($prep) . ' мм</strong></li>'
        . '      <li>Облачность <strong>' . $cloud . '%</strong></li>'
        . '    </ul>'
        . '  </div>'
        . '</section>'
        . '<h2>Прогноз на 7 дней</h2>'
        . '<ul class="days">' . $cards . '</ul>';
}

/* ----------------------------------------------------------------- роутинг */

header('Referrer-Policy: strict-origin-when-cross-origin');

try {
    ensure_tables();

    $lat  = array_key_exists('lat', $_GET) ? filter_var($_GET['lat'], FILTER_VALIDATE_FLOAT) : null;
    $lon  = array_key_exists('lon', $_GET) ? filter_var($_GET['lon'], FILTER_VALIDATE_FLOAT) : null;
    $city = clean_str((string) ($_GET['city'] ?? ''));
    $name = clean_str((string) ($_GET['name'] ?? ''));
    $sub  = clean_str((string) ($_GET['sub'] ?? ''));
    // Публичное принудительное обновление отключено: кэш обновляет cron,
    // а параметр refresh из URL больше не влияет на запросы к API.
    $refresh = false;

    $latOk  = is_float($lat)  && abs($lat) <= 90;
    $lonOk  = is_float($lon)  && abs($lon) <= 180;

    if ($latOk && $lonOk && $name !== '') {
        $q  = ['lat' => $lat, 'lon' => $lon, 'name' => $name, 'sub' => $sub];
        log_visit(ensure_location($lat, $lon, $name, $sub), 0);
        $f  = forecast_data($lat, $lon, $refresh);
        $body = forecast_block($f['payload'], $name, $sub, $f['stale'], $q);
        $ttl  = 'Погода — ' . $name;
    } elseif ($city !== '') {
        $results = geocode($city);
        if ($results === []) {
            $body = '<h1>Город не найден</h1>'
                . '<p class="notice">Результатов для «' . e($city) . '» нет. Проверьте написание или введите другой город.</p>'
                . search_block($city);
            $ttl = 'Погода — город не найден';
        } else {
            $exact = null;
            foreach ($results as $r) {
                if (mb_strtolower(trim((string) ($r['name'] ?? ''))) === mb_strtolower($city)) {
                    $exact = $r;
                    break;
                }
            }
            if ($exact !== null || count($results) === 1) {
                $r     = $exact ?? $results[0];
                $parts = array_filter([(string) ($r['admin1'] ?? ''), (string) ($r['country'] ?? '')]);
                $rName = (string) $r['name'];
                $rLat  = round((float) $r['latitude'], 4);
                $rLon  = round((float) $r['longitude'], 4);
                log_visit(ensure_location($rLat, $rLon, $rName, implode(', ', $parts), (string) ($r['timezone'] ?? '')), 0);
                $f     = forecast_data($rLat, $rLon, $refresh);
                $body  = forecast_block($f['payload'], $rName, implode(', ', $parts), $f['stale'],
                    ['lat' => $rLat, 'lon' => $rLon, 'name' => $rName, 'sub' => implode(', ', $parts)]);
                $ttl   = 'Погода — ' . $rName;
            } else {
                $body = '<h1>Погода в любом городе</h1>' . search_block($city)
                    . '<p class="lead">Найдено несколько подходящих городов:</p>' . results_block($results, $city)
                    . popular_block();
                $ttl = 'Погода — выбор города';
            }
        }
    } elseif ($latOk !== $lonOk) {
        // задан только один из параметров координат
        throw new InvalidArgumentException('Некорректные координаты.');
    } else {
        $body = '<h1>Погода в любом городе</h1>'
            . '<p class="lead">Введите название города — покажем текущую погоду и прогноз на 7 дней.</p>'
            . search_block()
            . popular_block();
        $ttl = 'Погода — текущая погода и прогноз на 7 дней';
    }
} catch (InvalidArgumentException $ex) {
    $body = '<h1>Ошибка запроса</h1><p class="error">' . e($ex->getMessage()) . '</p>' . search_block();
    $ttl  = 'Погода — ошибка запроса';
} catch (Throwable $ex) {
    error_log('[weather] ' . $ex->getMessage());
    $body = '<h1>Не получилось получить погоду</h1>'
        . '<p class="error">Попробуйте обновить страницу через минуту.</p>' . search_block();
    $ttl  = 'Погода — временная ошибка';
}

echo page_html($ttl, $body);
