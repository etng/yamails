<?php
declare(strict_types=1);

/*
 * Send a plain-text email through the local sendmail-compatible binary.
 *
 * On the yamails origin host, Postfix provides /usr/sbin/sendmail. Messages submitted
 * this way still pass through Postfix and OpenDKIM, so DKIM signing applies.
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
    if (preg_match('/[^\x20-\x7E]/', $subject) !== 1) {
        return '=?UTF-8?B?' . base64_encode($subject) . '?=';
    }
    return $subject;
}

function message_id(string $from): string
{
    $domain = substr(strrchr($from, '@') ?: '@localhost', 1);
    return sprintf('<%s.%d@%s>', bin2hex(random_bytes(8)), time(), $domain);
}

$sendmail = env_string('SENDMAIL_PATH', '/usr/sbin/sendmail');
$from = assert_email(env_string('MAIL_FROM', 'web@example.com'), 'MAIL_FROM');
$to = assert_email(env_string('MAIL_TO'), 'MAIL_TO');
$subject = encode_subject(env_string('MAIL_SUBJECT', 'PHP sendmail test'));
$body = env_string('MAIL_BODY', "Hello from PHP sendmail.\n");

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

$process = proc_open(
    [$sendmail, '-t', '-i', '-f', $from],
    [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ],
    $pipes
);

if (!is_resource($process)) {
    fwrite(STDERR, "Unable to start sendmail: {$sendmail}\n");
    exit(1);
}

fwrite($pipes[0], $message);
fclose($pipes[0]);
$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);

$exitCode = proc_close($process);
if ($exitCode !== 0) {
    fwrite(STDERR, "sendmail failed with exit code {$exitCode}\n");
    if ($stdout !== '') {
        fwrite(STDERR, $stdout . "\n");
    }
    if ($stderr !== '') {
        fwrite(STDERR, $stderr . "\n");
    }
    exit($exitCode);
}

printf("Queued email through sendmail: from=%s to=%s\n", $from, $to);

