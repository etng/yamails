<?php
declare(strict_types=1);

/*
 * Send a plain-text email through SMTP without a PHP mail SDK.
 *
 * Defaults target the local Postfix listener on the yamails origin host:
 * SMTP_HOST=127.0.0.1 SMTP_PORT=25 SMTP_ENCRYPTION=none
 *
 * For an external relay, use STARTTLS and authentication:
 * SMTP_HOST=smtp.example.com SMTP_PORT=587 SMTP_ENCRYPTION=starttls
 * SMTP_USERNAME=... SMTP_PASSWORD=...
 */

function env_string(string $name, ?string $default = null): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        if ($default === null) {
            fwrite(STDERR, "Missing required env: {$name}\n");
            exit(2);
        }
        return $default;
    }
    return $value;
}

function env_bool(string $name, bool $default = false): bool
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        return $default;
    }
    return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
}

function assert_no_header_injection(string $value, string $field): void
{
    if (preg_match('/[\r\n]/', $value) === 1) {
        fwrite(STDERR, "Invalid {$field}: header injection characters are not allowed\n");
        exit(2);
    }
}

function assert_email(string $value, string $field): string
{
    assert_no_header_injection($value, $field);
    if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
        fwrite(STDERR, "Invalid {$field}: {$value}\n");
        exit(2);
    }
    return $value;
}

function encode_subject(string $subject): string
{
    assert_no_header_injection($subject, 'MAIL_SUBJECT');
    if (preg_match('/[^\x20-\x7E]/', $subject) === 1) {
        return '=?UTF-8?B?' . base64_encode($subject) . '?=';
    }
    return $subject;
}

function message_id(string $from): string
{
    $domain = substr(strrchr($from, '@') ?: '@localhost', 1);
    return sprintf('<%s.%d@%s>', bin2hex(random_bytes(8)), time(), $domain);
}

function smtp_read($socket): array
{
    $response = '';
    while (($line = fgets($socket, 2048)) !== false) {
        $response .= $line;
        if (strlen($line) >= 4 && $line[3] === ' ') {
            break;
        }
    }
    if ($response === '') {
        throw new RuntimeException('SMTP server closed the connection');
    }
    return [(int) substr($response, 0, 3), $response];
}

function smtp_write($socket, string $line): void
{
    fwrite($socket, $line . "\r\n");
}

function smtp_expect($socket, array $codes, string $line): string
{
    smtp_write($socket, $line);
    [$code, $response] = smtp_read($socket);
    if (!in_array($code, $codes, true)) {
        throw new RuntimeException("SMTP command failed: {$line}\n{$response}");
    }
    return $response;
}

function smtp_data_body(string $message): string
{
    $normalized = preg_replace("/\r\n|\r|\n/", "\r\n", $message);
    $lines = explode("\r\n", $normalized ?? $message);
    foreach ($lines as &$line) {
        if (str_starts_with($line, '.')) {
            $line = '.' . $line;
        }
    }
    unset($line);
    return implode("\r\n", $lines);
}

$host = env_string('SMTP_HOST', '127.0.0.1');
$port = (int) env_string('SMTP_PORT', '25');
$encryption = strtolower(env_string('SMTP_ENCRYPTION', 'none'));
$timeout = (float) env_string('SMTP_TIMEOUT', '20');
$allowInsecure = env_bool('SMTP_ALLOW_INSECURE', false);

$from = assert_email(env_string('MAIL_FROM', 'web@example.com'), 'MAIL_FROM');
$to = assert_email(env_string('MAIL_TO'), 'MAIL_TO');
$subject = encode_subject(env_string('MAIL_SUBJECT', 'PHP SMTP test'));
$body = env_string('MAIL_BODY', "Hello from PHP SMTP.\n");
$username = getenv('SMTP_USERNAME') ?: '';
$password = getenv('SMTP_PASSWORD') ?: '';

$sslOptions = [
    'ssl' => [
        'verify_peer' => !$allowInsecure,
        'verify_peer_name' => !$allowInsecure,
        'peer_name' => $host,
    ],
];
$context = stream_context_create($sslOptions);
$scheme = $encryption === 'ssl' ? 'ssl' : 'tcp';
$socket = stream_socket_client(
    "{$scheme}://{$host}:{$port}",
    $errno,
    $errstr,
    $timeout,
    STREAM_CLIENT_CONNECT,
    $context
);

if ($socket === false) {
    fwrite(STDERR, "Unable to connect to SMTP server {$host}:{$port}: {$errstr} ({$errno})\n");
    exit(1);
}
stream_set_timeout($socket, (int) $timeout);

try {
    [$code, $banner] = smtp_read($socket);
    if ($code !== 220) {
        throw new RuntimeException("Unexpected SMTP banner:\n{$banner}");
    }

    smtp_expect($socket, [250], 'EHLO ' . env_string('SMTP_EHLO_DOMAIN', 'localhost'));

    if ($encryption === 'starttls') {
        smtp_expect($socket, [220], 'STARTTLS');
        if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            throw new RuntimeException('Unable to enable STARTTLS');
        }
        smtp_expect($socket, [250], 'EHLO ' . env_string('SMTP_EHLO_DOMAIN', 'localhost'));
    } elseif (!in_array($encryption, ['none', 'ssl'], true)) {
        throw new RuntimeException('SMTP_ENCRYPTION must be one of: none, starttls, ssl');
    }

    if ($username !== '' || $password !== '') {
        if ($username === '' || $password === '') {
            throw new RuntimeException('SMTP_USERNAME and SMTP_PASSWORD must be set together');
        }
        smtp_expect($socket, [334], 'AUTH LOGIN');
        smtp_expect($socket, [334], base64_encode($username));
        smtp_expect($socket, [235], base64_encode($password));
    }

    $message = implode("\r\n", [
        "From: {$from}",
        "To: {$to}",
        "Subject: {$subject}",
        'Date: ' . date(DATE_RFC2822),
        'Message-ID: ' . message_id($from),
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
        '',
        $body,
    ]);

    smtp_expect($socket, [250], "MAIL FROM:<{$from}>");
    smtp_expect($socket, [250, 251], "RCPT TO:<{$to}>");
    smtp_expect($socket, [354], 'DATA');
    smtp_expect($socket, [250], smtp_data_body($message) . "\r\n.");
    smtp_expect($socket, [221], 'QUIT');
} catch (Throwable $e) {
    fclose($socket);
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

fclose($socket);
printf("Queued email through SMTP: server=%s:%d from=%s to=%s\n", $host, $port, $from, $to);

