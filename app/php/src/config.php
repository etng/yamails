<?php
declare(strict_types=1);

function mailwebhook_env(string $name, ?string $default = null): string
{
    $value = getenv($name);
    if (($value === false || $value === '') && isset($_SERVER[$name])) {
        $value = (string) $_SERVER[$name];
    }
    if ($value === false || $value === '') {
        if ($default === null) {
            mailwebhook_reject(500, "missing env: {$name}");
        }
        return $default;
    }
    return $value;
}

function mailwebhook_request_header(string $name): string
{
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    return isset($_SERVER[$key]) ? (string) $_SERVER[$key] : '';
}

function mailwebhook_secret(string $envName, string $fileEnvName, string $missingMessage): string
{
    $secret = getenv($envName);
    if (($secret === false || $secret === '') && isset($_SERVER[$envName])) {
        $secret = (string) $_SERVER[$envName];
    }
    if ($secret !== false && $secret !== '') {
        return trim($secret);
    }

    $secretFile = getenv($fileEnvName);
    if (($secretFile === false || $secretFile === '') && isset($_SERVER[$fileEnvName])) {
        $secretFile = (string) $_SERVER[$fileEnvName];
    }
    if ($secretFile !== false && $secretFile !== '') {
        $secret = @file_get_contents($secretFile);
        if ($secret !== false && trim($secret) !== '') {
            return trim($secret);
        }
    }

    mailwebhook_reject(500, $missingMessage);
}

function mailwebhook_reject(int $status, string $message): never
{
    http_response_code($status);
    header('content-type: text/plain; charset=utf-8');
    echo $message . "\n";
    exit;
}

function mailwebhook_json_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('content-type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    exit;
}

function mailwebhook_db_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    $values = [];
    $envFile = getenv('EMAIL_DB_ENV_FILE');
    if (($envFile === false || $envFile === '') && isset($_SERVER['EMAIL_DB_ENV_FILE'])) {
        $envFile = (string) $_SERVER['EMAIL_DB_ENV_FILE'];
    }
    if (($envFile === false || $envFile === '') && is_readable('/etc/yamails/mail-db.env')) {
        $envFile = '/etc/yamails/mail-db.env';
    }
    if ($envFile !== false && $envFile !== '' && is_readable($envFile)) {
        $parsed = parse_ini_file($envFile, false, INI_SCANNER_RAW);
        if (is_array($parsed)) {
            $values = $parsed;
        }
    }

    foreach (['EMAIL_DB_DSN', 'EMAIL_DB_USER', 'EMAIL_DB_PASSWORD', 'EMAIL_ATTACHMENT_DIR', 'EMAIL_SETTINGS_FILE', 'EMAIL_DISPLAY_TIMEZONE', 'MAIL_DOMAIN', 'SENDMAIL_PATH', 'MAX_OUTBOUND_UPLOAD_BYTES'] as $key) {
        $value = getenv($key);
        if (($value === false || $value === '') && isset($_SERVER[$key])) {
            $value = (string) $_SERVER[$key];
        }
        if ($value !== false && $value !== '') {
            $values[$key] = $value;
        }
    }

    $values['EMAIL_DB_DSN'] = $values['EMAIL_DB_DSN'] ?? 'mysql:host=127.0.0.1;dbname=email;charset=utf8mb4';
    $values['EMAIL_DB_USER'] = $values['EMAIL_DB_USER'] ?? 'yamails';
    $values['EMAIL_DB_PASSWORD'] = $values['EMAIL_DB_PASSWORD'] ?? '';
    $values['EMAIL_ATTACHMENT_DIR'] = $values['EMAIL_ATTACHMENT_DIR'] ?? '/var/lib/yamails/attachments';
    $values['EMAIL_SETTINGS_FILE'] = $values['EMAIL_SETTINGS_FILE'] ?? '/var/lib/yamails/dashboard-settings.env';
    $values['EMAIL_DISPLAY_TIMEZONE'] = $values['EMAIL_DISPLAY_TIMEZONE'] ?? 'Asia/Shanghai';
    $values['MAIL_DOMAIN'] = strtolower($values['MAIL_DOMAIN'] ?? 'example.com');
    $values['SENDMAIL_PATH'] = $values['SENDMAIL_PATH'] ?? '/usr/sbin/sendmail';
    $values['MAX_OUTBOUND_UPLOAD_BYTES'] = (string) ($values['MAX_OUTBOUND_UPLOAD_BYTES'] ?? '10485760');

    return $config = $values;
}

function mailwebhook_pdo(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $config = mailwebhook_db_config();
    $pdo = new PDO(
        $config['EMAIL_DB_DSN'],
        $config['EMAIL_DB_USER'],
        $config['EMAIL_DB_PASSWORD'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    return $pdo;
}
