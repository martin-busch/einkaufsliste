<?php
declare(strict_types=1);

/**
 * Minimaler SMTP-Client (STARTTLS + AUTH LOGIN) ohne externe Abhängigkeiten.
 * Sendet UTF-8-Textmails über den in config.php hinterlegten SMTP-Zugang.
 */

function smtp_read($fp): string
{
    $data = '';
    while (($line = fgets($fp, 1024)) !== false) {
        $data .= $line;
        if (strlen($line) >= 4 && $line[3] === ' ') {
            break;
        }
    }
    return $data;
}

function smtp_cmd($fp, string $cmd, array $expect): string
{
    if ($cmd !== '') {
        fwrite($fp, $cmd . "\r\n");
    }
    $resp = smtp_read($fp);
    $code = (int)substr($resp, 0, 3);
    if (!in_array($code, $expect, true)) {
        throw new RuntimeException('SMTP-Fehler nach "' . strtok($cmd, ' ') . '": ' . trim($resp));
    }
    return $resp;
}

function send_mail(string $to, string $subject, string $body): bool
{
    $host = (string)cfg('smtp', 'host');
    $port = (int)cfg('smtp', 'port');
    $from = (string)cfg('smtp', 'from');

    try {
        $fp = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 15);
        if (!$fp) {
            throw new RuntimeException("Verbindung fehlgeschlagen: $errstr ($errno)");
        }
        stream_set_timeout($fp, 15);

        smtp_cmd($fp, '', [220]);
        smtp_cmd($fp, 'EHLO ' . parse_url(app_url(), PHP_URL_HOST), [250]);
        smtp_cmd($fp, 'STARTTLS', [220]);
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            throw new RuntimeException('TLS-Handshake fehlgeschlagen.');
        }
        smtp_cmd($fp, 'EHLO ' . parse_url(app_url(), PHP_URL_HOST), [250]);
        smtp_cmd($fp, 'AUTH LOGIN', [334]);
        smtp_cmd($fp, base64_encode((string)cfg('smtp', 'user')), [334]);
        smtp_cmd($fp, base64_encode((string)cfg('smtp', 'pass')), [235]);
        smtp_cmd($fp, "MAIL FROM:<{$from}>", [250]);
        smtp_cmd($fp, "RCPT TO:<{$to}>", [250, 251]);
        smtp_cmd($fp, 'DATA', [354]);

        $fromName = mb_encode_mimeheader((string)cfg('smtp', 'from_name'), 'UTF-8');
        $headers = [
            'Date: ' . date('r'),
            "From: {$fromName} <{$from}>",
            "To: <{$to}>",
            'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8'),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=utf-8',
            'Content-Transfer-Encoding: base64',
            'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . parse_url(app_url(), PHP_URL_HOST) . '>',
        ];
        $payload = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($body)) . "\r\n.";
        smtp_cmd($fp, $payload, [250]);
        smtp_cmd($fp, 'QUIT', [221]);
        fclose($fp);
        return true;
    } catch (Throwable $e) {
        error_log('Mailversand an ' . $to . ' fehlgeschlagen: ' . $e->getMessage());
        if (isset($fp) && is_resource($fp)) {
            fclose($fp);
        }
        return false;
    }
}

function send_password_mail(array $user, string $rawToken, bool $isReset): bool
{
    $appName = (string)cfg('app', 'name');
    $link = app_url('set-password.php') . '?token=' . $rawToken;
    if ($isReset) {
        $subject = $appName . ' – Passwort zurücksetzen';
        $body = "Hallo {$user['name']},\n\n"
              . "für deinen Zugang zur „{$appName}“ (Benutzername: {$user['username']}) "
              . "wurde ein Passwort-Reset angefordert.\n\n"
              . "Unter folgendem Link kannst du ein neues Passwort setzen:\n{$link}\n\n"
              . "Der Link ist 48 Stunden gültig. Falls du das nicht angefordert hast, kannst du diese Mail ignorieren.\n";
    } else {
        $subject = $appName . ' – Zugang aktivieren';
        $body = "Hallo {$user['name']},\n\n"
              . "für dich wurde ein Zugang zur „{$appName}“ angelegt.\n"
              . "Dein Benutzername: {$user['username']}\n\n"
              . "Unter folgendem Link kannst du dein Passwort setzen und dein Profil aktivieren:\n{$link}\n\n"
              . "Der Link ist 48 Stunden gültig.\n\nViel Spaß beim Einkaufen!\n";
    }
    return send_mail($user['email'], $subject, $body);
}
