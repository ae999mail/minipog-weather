<?php
declare(strict_types=1);

/**
 * Обработчик формы заявки личного сайта.
 * Классический POST без JavaScript: валидация → антиспам → SMTP → 303 на «спасибо».
 */

define('CONTACT_APP', 1);
require __DIR__ . '/mailer.php';

const CONTACT_CONFIG    = '/etc/pa-deploy/mail.php';
const CONTACT_RATE_FILE = '/var/lib/pa-deploy/contact-rate.json';
const CONTACT_EMAIL     = 'ae999@mail.ru';

header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Content-Type-Options: nosniff');

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

function contact_page(string $title, string $message): string
{
    return '<!doctype html>' . "\n"
        . '<html lang="ru">' . "\n"
        . '<head>' . "\n"
        . '  <meta charset="utf-8">' . "\n"
        . '  <meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
        . '  <meta name="robots" content="noindex">' . "\n"
        . '  <title>' . e($title) . ' — Алексей Еремин</title>' . "\n"
        . '  <link rel="stylesheet" href="styles.css?v=2">' . "\n"
        . '  <link rel="icon" href="../favicon.ico?v=4">' . "\n"
        . '</head>' . "\n"
        . '<body>' . "\n"
        . '<main class="section">' . "\n"
        . '<div class="container">' . "\n"
        . '  <p class="eyebrow">Алексей Еремин</p>' . "\n"
        . '  <h1>' . e($title) . '</h1>' . "\n"
        . '  <p>' . e($message) . '</p>' . "\n"
        . '  <p><a class="button button--primary" href="/about/">Вернуться на сайт</a></p>' . "\n"
        . '</div>' . "\n"
        . '</main>' . "\n"
        . '</body>' . "\n"
        . '</html>';
}

function contact_fail(int $code, string $title, string $message): never
{
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo contact_page($title, $message);
    exit;
}

function contact_field(string $name, int $max): string
{
    $v = $_POST[$name] ?? '';
    if (!is_string($v)) {
        return '';
    }
    $v = trim($v);
    if (!mb_check_encoding($v, 'UTF-8')) {
        $v = (string) @iconv('CP1251', 'UTF-8//IGNORE', $v);
    }
    $v = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v);
    return mb_substr($v, 0, $max);
}

/** Лимит заявок: 5 в час с одного IP и 50 в час всего. Хранится хеш IP, не сам IP. */
function contact_rate_ok(string $ip, string $salt): bool
{
    $dir = dirname(CONTACT_RATE_FILE);
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $fh = @fopen(CONTACT_RATE_FILE, 'c+');
    if ($fh === false) {
        return true; // не блокируем форму из-за проблем с файлом
    }
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);
        return true;
    }
    $now  = time();
    $key  = hash_hmac('sha256', $ip, $salt);
    $data = json_decode((string) stream_get_contents($fh), true);
    $data = is_array($data) ? $data : [];

    $keep = [];
    $global = 0;
    foreach ($data as $k => $times) {
        if (!is_array($times)) {
            continue;
        }
        $times = array_values(array_filter($times, static fn($t) => is_int($t) && $t > $now - 3600));
        if ($times === []) {
            continue;
        }
        $keep[(string) $k] = $times;
        $global += count($times);
    }

    $mine = $keep[$key] ?? [];
    if (count($mine) >= 5 || $global >= 50) {
        flock($fh, LOCK_UN);
        fclose($fh);
        return false;
    }
    $keep[$key][] = $now;

    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, (string) json_encode($keep));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    return true;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: /about/', true, 303);
    exit;
}

$name    = contact_field('name', 100);
$contact = contact_field('contact', 200);
$company = contact_field('company', 150);
$task    = contact_field('task', 5000);
$trap    = contact_field('website', 200);

// Honeypot: скрытое поле, которое заполняют только роботы.
if ($trap !== '') {
    contact_fail(400, 'Заявка не отправлена', 'Похоже, форму заполнил робот. Если это ошибка — напишите на ' . CONTACT_EMAIL . '.');
}

// Если браузер передал Origin или Referer, они должны быть с нашего сайта.
$allowedHosts = ['minipog.ru', 'www.minipog.ru', 'zerocoder.aebra.ru'];
$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin !== '') {
    $originHost = mb_strtolower((string) (parse_url($origin, PHP_URL_HOST) ?: ''));
    if (!in_array($originHost, $allowedHosts, true)) {
        contact_fail(400, 'Заявка не отправлена', 'Запрос пришёл не с нашего сайта. Напишите напрямую на ' . CONTACT_EMAIL . '.');
    }
}

$referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
$refHost = '';
if ($referer !== '') {
    $refHost = mb_strtolower((string) (parse_url($referer, PHP_URL_HOST) ?: ''));
    if (!in_array($refHost, $allowedHosts, true)) {
        contact_fail(400, 'Заявка не отправлена', 'Запрос пришёл не с нашего сайта. Напишите напрямую на ' . CONTACT_EMAIL . '.');
    }
}

// Имя сервера, на который зашёл посетитель (для темы письма).
$host = mb_strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
$host = (string) preg_replace('/:\d+$/', '', $host);
if (!in_array($host, $allowedHosts, true)) {
    $host = in_array($refHost, $allowedHosts, true) ? $refHost : 'сайт';
}

if ($name === '' || $contact === '' || $task === '') {
    contact_fail(422, 'Проверьте форму', 'Заполните имя, способ связи и описание задачи.');
}

$cfg = null;
if (is_file(CONTACT_CONFIG)) {
    $cfg = require CONTACT_CONFIG;
}
if (!is_array($cfg)
    || (string) ($cfg['smtp_host'] ?? '') === ''
    || (string) ($cfg['smtp_user'] ?? '') === ''
    || (string) ($cfg['smtp_pass'] ?? '') === ''
    || (string) ($cfg['to_email'] ?? '') === ''
) {
    error_log('[contact] SMTP не настроен: ' . CONTACT_CONFIG);
    contact_fail(503, 'Отправка временно недоступна', 'Напишите, пожалуйста, напрямую на ' . CONTACT_EMAIL . '.');
}

$ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
if (!contact_rate_ok($ip, (string) ($cfg['ip_salt'] ?? ''))) {
    contact_fail(429, 'Слишком много заявок', 'Попробуйте позже или напишите напрямую на ' . CONTACT_EMAIL . '.');
}

$replyTo  = filter_var($contact, FILTER_VALIDATE_EMAIL) ? $contact : '';
$subject  = 'Заявка с сайта: ' . $name . ' (' . $host . ')';
$body     = 'Новая заявка с личного сайта (' . $host . ")\n\n"
    . 'Имя: ' . $name . "\n"
    . 'Контакт: ' . $contact . "\n"
    . 'Компания: ' . ($company !== '' ? $company : '—') . "\n\n"
    . "Описание задачи:\n" . $task . "\n\n"
    . "---\n"
    . 'Отправлено: ' . date('d.m.Y H:i:s') . "\n"
    . 'Страница: ' . ($referer !== '' ? $referer : '/about/') . "\n";

try {
    smtp_send_message($cfg, (string) $cfg['to_email'], $subject, $body, $replyTo);
} catch (Throwable $ex) {
    error_log('[contact] ' . $ex->getMessage());
    contact_fail(503, 'Не удалось отправить', 'Попробуйте ещё раз через минуту или напишите напрямую на ' . CONTACT_EMAIL . '.');
}

header('Location: /about/thanks.html', true, 303);
exit;
