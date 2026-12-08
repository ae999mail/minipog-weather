<?php
declare(strict_types=1);

if (!defined('CONTACT_APP')) {
    http_response_code(404);
    exit;
}

/**
 * Отправка текстового письма через SMTP.
 * $cfg: smtp_host, smtp_port, smtp_secure (ssl|tls), smtp_user, smtp_pass,
 *       from_email, from_name, ehlo_name.
 */
function smtp_send_message(array $cfg, string $to, string $subject, string $body, string $replyTo = ''): void
{
    $host   = (string) ($cfg['smtp_host'] ?? '');
    $port   = (int) ($cfg['smtp_port'] ?? 465);
    $secure = (string) ($cfg['smtp_secure'] ?? 'ssl');
    $user   = (string) ($cfg['smtp_user'] ?? '');
    $pass   = (string) ($cfg['smtp_pass'] ?? '');
    $from   = (string) ($cfg['from_email'] ?? '');
    $fromNm = (string) ($cfg['from_name'] ?? 'Сайт');

    $ctx = stream_context_create(['ssl' => [
        'verify_peer'      => true,
        'verify_peer_name' => true,
        'peer_name'        => $host,
    ]]);
    $prefix = $secure === 'ssl' ? 'ssl://' : 'tcp://';
    $fp = @stream_socket_client($prefix . $host . ':' . $port, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
    if ($fp === false) {
        throw new RuntimeException('SMTP: не удалось подключиться: ' . $errstr . ' (' . $errno . ')');
    }
    stream_set_timeout($fp, 20);

    $readResp = static function () use ($fp): array {
        $lines = [];
        while (($line = fgets($fp, 2048)) !== false) {
            $lines[] = rtrim($line, "\r\n");
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        if ($lines === []) {
            throw new RuntimeException('SMTP: пустой ответ сервера');
        }
        return [(int) substr($lines[0], 0, 3), implode("\n", $lines)];
    };
    $expect = static function (array $codes, string $step) use ($readResp): void {
        [$code, $text] = $readResp();
        if (!in_array($code, $codes, true)) {
            throw new RuntimeException('SMTP ' . $step . ': ' . $text);
        }
    };
    $write = static function (string $line) use ($fp): void {
        if (fwrite($fp, $line . "\r\n") === false) {
            throw new RuntimeException('SMTP: ошибка записи');
        }
    };

    $expect([220], 'приветствие');
    $write('EHLO ' . (string) ($cfg['ehlo_name'] ?? 'localhost'));
    $expect([250], 'EHLO');

    if ($secure === 'tls') {
        $write('STARTTLS');
        $expect([220], 'STARTTLS');
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            throw new RuntimeException('SMTP: не удалось включить TLS');
        }
        $write('EHLO ' . (string) ($cfg['ehlo_name'] ?? 'localhost'));
        $expect([250], 'EHLO/TLS');
    }

    $write('AUTH LOGIN');
    $expect([334], 'AUTH LOGIN');
    $write(base64_encode($user));
    $expect([334], 'AUTH USER');
    $write(base64_encode($pass));
    $expect([235], 'AUTH PASS');

    $write('MAIL FROM:<' . $from . '>');
    $expect([250], 'MAIL FROM');
    $write('RCPT TO:<' . $to . '>');
    $expect([250, 251], 'RCPT TO');
    $write('DATA');
    $expect([354], 'DATA');

    $domain  = substr((string) (strrchr($from, '@') ?: '@localhost'), 1);
    $headers = [
        'Date: ' . date(DATE_RFC2822),
        'From: =?UTF-8?B?' . base64_encode($fromNm) . '?= <' . $from . '>',
        'To: <' . $to . '>',
        'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
    ];
    if ($replyTo !== '') {
        $headers[] = 'Reply-To: <' . $replyTo . '>';
    }
    $data = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($body), 76, "\r\n");
    $data = (string) preg_replace('/^\./m', '..', $data);
    if (fwrite($fp, $data . "\r\n.\r\n") === false) {
        throw new RuntimeException('SMTP: ошибка отправки письма');
    }
    $expect([250], 'отправка');

    $write('QUIT');
    fclose($fp);
}
