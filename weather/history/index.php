<?php
declare(strict_types=1);

/**
 * История погодных данных (Open-Meteo Historical / ERA5).
 * Навигация: годы -> месяцы -> таблица «день x [00,06,12,18] часов».
 */

define('WEATHER_APP', 1);
require dirname(__DIR__) . '/lib.php';

const HOUR_KEYS = ['0', '6', '12', '18'];
const HOUR_LABELS = ['00:00', '06:00', '12:00', '18:00'];
const MON_SHORT = [1 => 'Янв', 2 => 'Фев', 3 => 'Мар', 4 => 'Апр', 5 => 'Май', 6 => 'Июн',
    7 => 'Июл', 8 => 'Авг', 9 => 'Сен', 10 => 'Окт', 11 => 'Ноя', 12 => 'Дек'];

/** Целое из GET с диапазоном; принимает «06» с ведущим нулём (filter_var это не допускает). */
function parse_int(string $raw, int $min, int $max, string $what): int
{
    if (!preg_match('/^\d{1,4}$/', $raw)) {
        throw new InvalidArgumentException('Укажите корректный ' . $what . '.');
    }
    $v = (int) $raw;
    if ($v < $min || $v > $max) {
        throw new InvalidArgumentException('Укажите корректный ' . $what . '.');
    }
    return $v;
}

/* -------------------------------------------------------------------- виды */

function hist_page_html(string $title, string $body): string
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
        . '<footer>Данные: <a href="https://open-meteo.com/" target="_blank" rel="noopener noreferrer">Open-Meteo</a>'
        . ' (реанализ ERA5 до ' . e(hist_era5_end()) . ', хвост месяца — из архивных прогнозов ICON/GFS)'
        . ' · <a href="/about/">Личный сайт</a></footer>' . "\n"
        . '</main>' . "\n"
        . '</body>' . "\n"
        . '</html>';
}

function hist_link(array $extra, array $base): string
{
    return '/history/?' . e(http_build_query(array_merge($base, $extra)));
}

const SUM_HEADERS = '<th>Дней</th><th class="s-min">Мин °C</th><th class="s-avg">Средняя °C</th><th class="s-max">Макс °C</th>';

function summary_cells(array $sum): string
{
    return '<td class="num s-min">' . fmt_num($sum['min'], '%.1f') . '</td>'
        . '<td class="num s-avg">' . fmt_num($sum['avg'], '%.1f') . '</td>'
        . '<td class="num s-max">' . fmt_num($sum['max'], '%.1f') . '</td>';
}

function years_block(array $base, string $rangeStart, string $rangeEnd, float $lat, float $lon, bool $refresh): string
{
    $startYear = (int) substr($rangeStart, 0, 4);
    $endYear   = (int) substr($rangeEnd, 0, 4);
    $rows = '';
    $byYear = [];
    for ($y = $endYear; $y >= $startYear; $y--) {
        $segStart = max($rangeStart, $y . '-01-01');
        $segEnd   = min($rangeEnd, $y . '-12-31');
        $days     = (int) ((strtotime($segEnd) - strtotime($segStart)) / 86400) + 1;
        $partial  = $segStart !== $y . '-01-01' ? ' · с ' . date('d.m.Y', strtotime($segStart)) : '';
        $sum = period_summary(history_stats($lat, $lon, $segStart, $segEnd, $refresh, $base['name'], $base['sub']), $segStart, $segEnd);
        $byYear[$y] = $sum;
        $rows .= '<tr>'
            . '<td class="dcell"><a href="' . hist_link(['year' => $y], $base) . '">' . $y . '</a>'
            . ($partial !== '' ? '<span class="msub">' . e($partial) . '</span>' : '') . '</td>'
            . '<td class="num">' . $days . '</td>'
            . summary_cells($sum)
            . '</tr>';
    }
    $html = '<h2>Выберите год</h2>'
        . '<p class="legend">Минимум, средняя и максимум температуры — суточные агрегаты за период (реанализ ERA5).</p>'
        . '<div class="histwrap"><table class="hist">'
        . '<thead><tr><th>Год</th>' . SUM_HEADERS . '</tr></thead>'
        . '<tbody>' . $rows . '</tbody></table></div>';
    ksort($byYear);
    $labels = []; $cm = []; $ca = []; $cx = [];
    foreach ($byYear as $y => $s) {
        $labels[] = (string) $y;
        $cm[] = $s['min']; $ca[] = $s['avg']; $cx[] = $s['max'];
    }
    $chart = svg_temp_chart('Годы', $labels, $cm, $ca, $cx);
    if ($chart !== '') {
        $html .= '<h2 class="charttitle">Динамика температуры по годам</h2>' . chart_legend() . $chart;
    }
    return $html;
}

function months_block(array $base, int $year, string $segStart, string $segEnd, float $lat, float $lon, bool $refresh): string
{
    $statsAll = history_stats($lat, $lon, $segStart, $segEnd, $refresh, $base['name'], $base['sub']);
    $m1 = (int) substr($segStart, 5, 2);
    $m2 = (int) substr($segEnd, 5, 2);
    $rows = '';
    $labels = []; $cm = []; $ca = []; $cx = [];
    for ($m = $m1; $m <= $m2; $m++) {
        $mm = sprintf('%02d', $m);
        $mStart = max($segStart, $year . '-' . $mm . '-01');
        $last   = date('t', strtotime($year . '-' . $mm . '-01'));
        $mEnd   = min($segEnd, $year . '-' . $mm . '-' . $last);
        $days   = (int) ((strtotime($mEnd) - strtotime($mStart)) / 86400) + 1;
        $partial = $mEnd < $year . '-' . $mm . '-' . $last ? ' · по ' . date('d.m.Y', strtotime($mEnd)) : '';
        $sum = period_summary($statsAll, $mStart, $mEnd);
        $labels[] = MON_SHORT[$m];
        $cm[] = $sum['min']; $ca[] = $sum['avg']; $cx[] = $sum['max'];
        $rows .= '<tr>'
            . '<td class="dcell"><a href="' . hist_link(['year' => $year, 'month' => $mm], $base) . '">'
            . MONTHS_RU[$m] . ' ' . $year . '</a>' . ($partial !== '' ? '<span class="msub">' . e($partial) . '</span>' : '') . '</td>'
            . '<td class="num">' . $days . '</td>'
            . summary_cells($sum)
            . '</tr>';
    }
    $html = '<h2>Выберите месяц наблюдений · ' . $year . '</h2>'
        . '<p class="legend">Минимум, средняя и максимум температуры месяца — суточные агрегаты ERA5.</p>'
        . '<div class="histwrap"><table class="hist">'
        . '<thead><tr><th>Месяц</th>' . SUM_HEADERS . '</tr></thead>'
        . '<tbody>' . $rows . '</tbody></table></div>';
    $chart = svg_temp_chart('Месяцы ' . $year . ' года', $labels, $cm, $ca, $cx);
    if ($chart !== '') {
        $html .= '<h2 class="charttitle">Динамика температуры по месяцам ' . $year . ' года</h2>' . chart_legend() . $chart;
    }
    return $html;
}

function fmt_num(mixed $v, string $fmt): string
{
    return is_int($v) || is_float($v) ? sprintf($fmt, (float) $v) : '—';
}

function month_table(array $days, array $stats, int $year, int $month, string $segEnd, string $lastOfMonth): string
{
    $from = $year . '-' . sprintf('%02d', $month) . '-01';
    $to   = min($segEnd, $lastOfMonth);
    $day  = new DateTimeImmutable($from);
    $end  = new DateTimeImmutable($to);
    $rows = '';
    $count = 0;
    $cLabels = []; $cMin = []; $cAvg = []; $cMax = [];
    while ($day->format('Y-m-d') <= $end->format('Y-m-d')) {
        $ymd   = $day->format('Y-m-d');
        $cells = '';
        foreach (HOUR_KEYS as $hk) {
            $m = $days[$ymd][$hk] ?? null;
            $t = $m['t'] ?? null;
            $tVal = is_int($t) || is_float($t) ? (float) $t : null;
            $cells .= '<td class="num' . temp_class($tVal) . '">' . fmt_num($t, '%.1f') . '</td>'
                . '<td class="num">' . fmt_num($m['h'] ?? null, '%d') . '</td>'
                . '<td class="num' . ((is_int($m['p'] ?? null) || is_float($m['p'] ?? null)) && (float) $m['p'] > 0 ? ' rain' : '') . '">'
                . fmt_num($m['p'] ?? null, '%.1f') . '</td>'
                . '<td class="num">' . fmt_num($m['w'] ?? null, '%.1f') . '</td>';
        }
        $s = $stats[$ymd] ?? [];
        $sMin = isset($s['min'])  && is_numeric((string) $s['min'])  ? (float) $s['min']  : null;
        $sMean = isset($s['mean']) && is_numeric((string) $s['mean']) ? (float) $s['mean'] : null;
        $sMax = isset($s['max'])  && is_numeric((string) $s['max'])  ? (float) $s['max']  : null;
        $cLabels[] = date('d.m', strtotime($ymd));
        $cMin[] = $sMin; $cAvg[] = $sMean; $cMax[] = $sMax;
        $cells .= '<td class="num s-min' . temp_class($sMin) . '">' . fmt_num($sMin, '%.1f') . '</td>'
            . '<td class="num s-avg">' . fmt_num($sMean, '%.1f') . '</td>'
            . '<td class="num s-max' . temp_class($sMax) . '">' . fmt_num($sMax, '%.1f') . '</td>';
        $rows .= '<tr><td class="dcell">' . weekday_short($ymd) . ', ' . date('d.m', strtotime($ymd)) . '</td>' . $cells . '</tr>';
        $count++;
        $day = $day->modify('+1 day');
    }
    $head2 = '';
    foreach (HOUR_LABELS as $hl) {
        $head2 .= '<th colspan="4">' . $hl . '</th>';
    }
    $head2 .= '<th colspan="3" class="grp">За сутки</th>';
    $head1 = '';
    foreach (HOUR_LABELS as $hl) {
        $head1 .= '<th title="Температура, °C">°C</th><th title="Влажность, %">%</th><th title="Осадки, мм">мм</th><th title="Ветер, м/с">м/с</th>';
    }
    $head1 .= '<th class="s-min" title="Минимум, °C">мин</th><th class="s-avg" title="Средняя, °C">ср</th><th class="s-max" title="Максимум, °C">макс</th>';
    $partial = '';
    if ($to < $lastOfMonth) {
        $partial = '<p class="notice">Месяц ещё не завершён: данные по ' . date('d.m.Y', strtotime($to)) . '.</p>';
    }
    $html = $partial
        . '<h2>' . MONTHS_RU[$month] . ' ' . $year . '</h2>'
        . '<p class="legend">Показания на 00:00, 06:00, 12:00 и 18:00 местного времени. '
        . 'В группе каждого часа: температура °C · влажность % · осадки мм · ветер м/с. '
        . '«За сутки»: минимум (синий) / средняя (зелёный) / максимум (красный), °C — суточные агрегаты ERA5.'
        . ($count === 0 ? ' · Ничего не найдено.' : '') . '</p>'
        . '<div class="histwrap"><table class="hist">'
        . '<thead><tr><th rowspan="2">Дата</th>' . $head2 . '</tr>'
        . '<tr>' . $head1 . '</tr></thead>'
        . '<tbody>' . $rows . '</tbody></table></div>';
    $chart = svg_temp_chart('Дни · ' . MONTHS_RU[$month] . ' ' . $year, $cLabels, $cMin, $cAvg, $cMax);
    if ($chart !== '') {
        $html .= '<h2 class="charttitle">Динамика температуры в течение месяца</h2>' . chart_legend() . $chart;
    }
    return $html;
}

/* ----------------------------------------------------------------- роутинг */

header('Referrer-Policy: strict-origin-when-cross-origin');

try {
    ensure_tables();

    $today      = new DateTimeImmutable('today');
    $rangeStart = HIST_START;
    $rangeEnd   = hist_tail_end();

    $lat  = array_key_exists('lat', $_GET) ? filter_var($_GET['lat'], FILTER_VALIDATE_FLOAT) : null;
    $lon  = array_key_exists('lon', $_GET) ? filter_var($_GET['lon'], FILTER_VALIDATE_FLOAT) : null;
    $name = clean_str((string) ($_GET['name'] ?? ''));
    $sub  = clean_str((string) ($_GET['sub'] ?? ''));
    // Публичное принудительное обновление отключено: параметр refresh из URL
    // больше не заставляет повторно тянуть архивные данные.
    $refresh = false;

    $latOk = is_float($lat)  && abs($lat) <= 90;
    $lonOk = is_float($lon)  && abs($lon) <= 180;

    if (!($latOk && $lonOk && $name !== '')) {
        throw new InvalidArgumentException('Откройте страницу города на главной и выберите вкладку «История».');
    }
    $base = ['lat' => $lat, 'lon' => $lon, 'name' => $name, 'sub' => $sub];
    log_visit(ensure_location($lat, $lon, $name, $sub), 1);
    $backHome = '<p class="back"><a href="/">&larr; На главную</a></p>';
    $tabs = tabs_nav('hist', $base);
    $h1   = '<h1>История погоды — ' . e($name) . '</h1>';
    $sub  = $sub !== '' ? '<p class="sub">' . e($sub) . '</p>' : '<p class="sub">&nbsp;</p>';

    if (isset($_GET['year'], $_GET['month'])) {
        $year  = parse_int((string) $_GET['year'],  (int) substr($rangeStart, 0, 4), (int) substr($rangeEnd, 0, 4), 'год');
        $month = parse_int((string) $_GET['month'], 1, 12, 'месяц');
        $segStart = max($rangeStart, $year . '-01-01');
        $segEnd   = min($rangeEnd, $year . '-12-31');
        $mm       = sprintf('%02d', $month);
        $last     = date('t', strtotime($year . '-' . $mm . '-01'));
        $from     = max($segStart, $year . '-' . $mm . '-01');
        $to       = min($segEnd, $year . '-' . $mm . '-' . $last);
        if ($from > $to || $month < (int) substr($segStart, 5, 2) || $month > (int) substr($segEnd, 5, 2)) {
            throw new InvalidArgumentException(MONTHS_RU[$month] . ' ' . $year . ' вне доступного периода истории.');
        }
        $data = history_data($lat, $lon, $from, $to, $refresh, $name, $sub);
        $notice = !empty($data['partial'])
            ? '<p class="notice">⚠️ Часть наблюдений не получена (сервис истории был недоступен) — отсутствующие значения показаны прочерком.</p>' : '';
        $tailNote = (int) ($data['tail'] ?? 0) > 0
            ? '<p class="notice">ℹ️ Последние дни предварительно получены из архивных прогнозов (ICON/GFS) и будут уточнены реанализом ERA5 в течение около 5 суток.</p>' : '';
        $back = '<p class="back"><a href="' . hist_link(['year' => $year], $base) . '">&larr; К списку месяцев</a></p>';
        $body = $backHome . $tabs . $h1 . $sub . $back . $notice . $tailNote
            . month_table($data['days'] ?? [], $data['stats'] ?? [], $year, $month, $segEnd, $year . '-' . $mm . '-' . $last);
        $ttl = 'История погоды — ' . $name . ' — ' . MONTHS_RU[$month] . ' ' . $year;
    } elseif (isset($_GET['year'])) {
        $year = parse_int((string) $_GET['year'], (int) substr($rangeStart, 0, 4), (int) substr($rangeEnd, 0, 4), 'год');
        $segStart = max($rangeStart, $year . '-01-01');
        $segEnd   = min($rangeEnd, $year . '-12-31');
        $back = '<p class="back"><a href="/history/?' . e(http_build_query($base)) . '">&larr; К выбору года</a></p>';
        $body = $backHome . $tabs . $h1 . $sub . $back . months_block($base, $year, $segStart, $segEnd, $lat, $lon, $refresh);
        $ttl = 'История погоды — ' . $name . ' — ' . $year;
    } else {
        $body = $backHome . $tabs . $h1 . $sub
            . '<p class="lead">Глубина истории: с ' . date('d.m.Y', strtotime($rangeStart))
            . ' по ' . date('d.m.Y', strtotime($rangeEnd)) . '. Откройте год, затем месяц — покажем ежедневные наблюдения.</p>'
            . years_block($base, $rangeStart, $rangeEnd, $lat, $lon, $refresh);
        $ttl = 'История погоды — ' . $name;
    }
} catch (InvalidArgumentException $ex) {
    $body = '<h1>Ошибка запроса</h1><p class="error">' . e($ex->getMessage()) . '</p>'
        . '<p class="back"><a href="/">&larr; На главную</a></p>';
    $ttl = 'История погоды — ошибка';
} catch (Throwable $ex) {
    error_log('[weather-history] ' . $ex->getMessage());
    $body = '<h1>Не получилось загрузить историю</h1>'
        . '<p class="error">Попробуйте повторить через минуту.</p>'
        . '<p class="back"><a href="/">&larr; На главную</a></p>';
    $ttl = 'История погоды — временная ошибка';
}

echo hist_page_html($ttl, $body);
