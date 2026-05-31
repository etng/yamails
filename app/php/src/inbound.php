<?php
declare(strict_types=1);

function mailwebhook_verify_worker_signature(string $body): void
{
    $secret = mailwebhook_secret('EMAIL_WEBHOOK_SECRET', 'EMAIL_WEBHOOK_SECRET_FILE', 'missing webhook secret');
    $timestamp = mailwebhook_request_header('x-mail-webhook-timestamp');
    $signature = mailwebhook_request_header('x-mail-webhook-signature');
    if ($timestamp === '' || $signature === '') {
        mailwebhook_reject(401, 'missing webhook signature');
    }
    if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300) {
        mailwebhook_reject(401, 'stale webhook timestamp');
    }

    $expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    if (!hash_equals($expected, $signature)) {
        mailwebhook_reject(401, 'invalid webhook signature');
    }
}

function mailwebhook_read_json_body(): array
{
    $body = file_get_contents('php://input');
    if ($body === false || $body === '') {
        mailwebhook_reject(400, 'empty body');
    }
    try {
        $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        mailwebhook_reject(400, 'invalid json');
    }
    if (!is_array($payload)) {
        mailwebhook_reject(400, 'invalid json');
    }
    return [$body, $payload];
}

function mailwebhook_handle_inbound(): never
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        mailwebhook_reject(405, 'method not allowed');
    }

    [$body, $payload] = mailwebhook_read_json_body();
    mailwebhook_verify_worker_signature($body);

    $rawBase64 = isset($payload['raw_base64']) ? (string) $payload['raw_base64'] : '';
    $rawBytes = base64_decode($rawBase64, true);
    if ($rawBytes === false) {
        mailwebhook_reject(400, 'invalid raw_base64');
    }

    $result = mailwebhook_store_inbound($payload, $rawBytes);
    mailwebhook_json_response($result, 202);
}

function mailwebhook_store_inbound(array $payload, string $rawBytes): array
{
    $pdo = mailwebhook_pdo();
    $parsed = mailwebhook_parse_mime($rawBytes);
    $headers = $parsed['headers'];
    $payloadHeaders = is_array($payload['headers'] ?? null) ? $payload['headers'] : [];

    $subject = mailwebhook_header_or_payload($headers, $payloadHeaders, 'subject');
    $receivedAt = mailwebhook_datetime_for_mysql((string) ($payload['received_at'] ?? 'now'), true);
    $dateHeader = mailwebhook_datetime_for_mysql(mailwebhook_header_or_payload($headers, $payloadHeaders, 'date'), false);
    $rawSha256 = hash('sha256', $rawBytes);
    $attachments = $parsed['attachments'];
    $payloadWithoutRaw = $payload;
    unset($payloadWithoutRaw['raw_base64']);

    $inbound = [
        'received_at' => $receivedAt,
        'envelope_from' => (string) ($payload['envelope']['from'] ?? ''),
        'envelope_to' => (string) ($payload['envelope']['to'] ?? ''),
        'header_from' => mailwebhook_header_or_payload($headers, $payloadHeaders, 'from'),
        'header_to' => mailwebhook_header_or_payload($headers, $payloadHeaders, 'to'),
        'cc' => mailwebhook_header_or_payload($headers, $payloadHeaders, 'cc'),
        'reply_to' => mailwebhook_header_or_payload($headers, $payloadHeaders, 'reply-to'),
        'subject' => $subject,
        'text_body' => $parsed['text_body'],
        'html_body' => $parsed['html_body'],
        'message_id' => mailwebhook_header_or_payload($headers, $payloadHeaders, 'message-id'),
        'in_reply_to' => mailwebhook_header_or_payload($headers, $payloadHeaders, 'in-reply-to'),
        'references_header' => mailwebhook_header_or_payload($headers, $payloadHeaders, 'references'),
        'date_header' => $dateHeader,
        'raw_size' => strlen($rawBytes),
        'raw_sha256' => $rawSha256,
        'headers_json' => json_encode($headers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'worker_payload_json' => json_encode($payloadWithoutRaw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'has_attachments' => count($attachments) > 0 ? 1 : 0,
        'attachments_count' => count($attachments),
    ];

    $pdo->beginTransaction();
    $attachmentDir = null;
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO inbounds (
                received_at, envelope_from, envelope_to, header_from, header_to, cc, reply_to, subject,
                text_body, html_body, message_id, in_reply_to, references_header, date_header,
                raw_size, raw_sha256, headers_json, worker_payload_json, has_attachments, attachments_count
            ) VALUES (
                :received_at, :envelope_from, :envelope_to, :header_from, :header_to, :cc, :reply_to, :subject,
                :text_body, :html_body, :message_id, :in_reply_to, :references_header, :date_header,
                :raw_size, :raw_sha256, :headers_json, :worker_payload_json, :has_attachments, :attachments_count
            )'
        );
        $stmt->execute($inbound);
        $inboundId = (int) $pdo->lastInsertId();
        $attachmentDir = mailwebhook_store_attachments($pdo, $inboundId, $attachments);
        $pdo->commit();
    } catch (PDOException $exc) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        mailwebhook_cleanup_dir($attachmentDir);
        if (mailwebhook_is_duplicate_key($exc)) {
            $existingId = mailwebhook_find_inbound_by_hash($pdo, $rawSha256);
            return ['ok' => true, 'duplicate' => true, 'id' => $existingId];
        }
        throw $exc;
    } catch (Throwable $exc) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        mailwebhook_cleanup_dir($attachmentDir);
        throw $exc;
    }

    openlog('yamails-webhook', LOG_PID, LOG_MAIL);
    syslog(LOG_INFO, sprintf(
        'inbound email stored id=%d from=%s to=%s subject=%s raw_bytes=%d attachments=%d',
        $inboundId,
        $inbound['envelope_from'],
        $inbound['envelope_to'],
        (string) $subject,
        $inbound['raw_size'],
        count($attachments)
    ));
    closelog();

    return ['ok' => true, 'id' => $inboundId, 'attachments' => count($attachments)];
}

function mailwebhook_store_attachments(PDO $pdo, int $inboundId, array $attachments): ?string
{
    if (!$attachments) {
        return null;
    }

    $config = mailwebhook_db_config();
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $dir = rtrim($config['EMAIL_ATTACHMENT_DIR'], '/') . '/' . $now->format('Y/m') . '/' . $inboundId;
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException("failed to create attachment directory: {$dir}");
    }

    $stmt = $pdo->prepare(
        'INSERT INTO inbound_attachments (
            inbound_id, filename, content_type, content_id, disposition, size_bytes, sha256, storage_path
        ) VALUES (
            :inbound_id, :filename, :content_type, :content_id, :disposition, :size_bytes, :sha256, :storage_path
        )'
    );

    foreach ($attachments as $index => $attachment) {
        $filename = mailwebhook_sanitize_attachment_filename((string) ($attachment['filename'] ?? 'attachment'));
        $sha256 = hash('sha256', $attachment['bytes']);
        $diskName = sprintf('%02d-%s-%s', $index + 1, substr($sha256, 0, 16), $filename);
        if (function_exists('mb_substr')) {
            $diskName = mb_substr($diskName, 0, 180, 'UTF-8');
        } else {
            $diskName = substr($diskName, 0, 180);
        }
        $path = $dir . '/' . $diskName;
        if (file_put_contents($path, $attachment['bytes'], LOCK_EX) === false) {
            throw new RuntimeException("failed to write attachment: {$path}");
        }
        chmod($path, 0640);

        $stmt->execute([
            'inbound_id' => $inboundId,
            'filename' => $filename,
            'content_type' => (string) ($attachment['content_type'] ?? 'application/octet-stream'),
            'content_id' => $attachment['content_id'] ?? null,
            'disposition' => $attachment['disposition'] ?? null,
            'size_bytes' => strlen($attachment['bytes']),
            'sha256' => $sha256,
            'storage_path' => $path,
        ]);
    }

    return $dir;
}

function mailwebhook_cleanup_dir(?string $dir): void
{
    if ($dir === null || !is_dir($dir)) {
        return;
    }
    foreach (glob($dir . '/*') ?: [] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    @rmdir($dir);
}

function mailwebhook_is_duplicate_key(PDOException $exc): bool
{
    $info = $exc->errorInfo;
    return isset($info[0], $info[1]) && $info[0] === '23000' && (int) $info[1] === 1062;
}

function mailwebhook_find_inbound_by_hash(PDO $pdo, string $rawSha256): ?int
{
    $stmt = $pdo->prepare('SELECT id FROM inbounds WHERE raw_sha256 = :raw_sha256 LIMIT 1');
    $stmt->execute(['raw_sha256' => $rawSha256]);
    $row = $stmt->fetch();
    return $row ? (int) $row['id'] : null;
}

function mailwebhook_header_or_payload(array $headers, array $payloadHeaders, string $name): ?string
{
    $key = strtolower($name);
    $value = $headers[$key] ?? $payloadHeaders[$key] ?? null;
    if ($value === null || $value === '') {
        return null;
    }
    return mailwebhook_decode_header_value((string) $value);
}

function mailwebhook_datetime_for_mysql(?string $value, bool $defaultNow): ?string
{
    $raw = trim((string) $value);
    if ($raw === '') {
        if (!$defaultNow) {
            return null;
        }
        $date = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    } else {
        try {
            $date = new DateTimeImmutable($raw);
        } catch (Exception) {
            if (!$defaultNow) {
                return null;
            }
            $date = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        }
    }
    return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
}

function mailwebhook_parse_mime(string $rawBytes): array
{
    if (function_exists('mailparse_msg_create')) {
        return mailwebhook_parse_mime_with_mailparse($rawBytes);
    }
    return mailwebhook_parse_mime_fallback($rawBytes);
}

function mailwebhook_parse_mime_with_mailparse(string $rawBytes): array
{
    $message = mailparse_msg_create();
    mailparse_msg_parse($message, $rawBytes);
    $structure = mailparse_msg_get_structure($message);
    $root = mailparse_msg_get_part($message, '1');
    $rootData = $root ? mailparse_msg_get_part_data($root) : [];
    $result = [
        'headers' => mailwebhook_normalize_headers($rootData['headers'] ?? []),
        'text_body' => '',
        'html_body' => '',
        'attachments' => [],
    ];

    foreach ($structure as $partId) {
        $part = mailparse_msg_get_part($message, $partId);
        if (!$part) {
            continue;
        }
        $data = mailparse_msg_get_part_data($part);
        $headers = mailwebhook_normalize_headers($data['headers'] ?? []);
        $contentType = strtolower((string) ($data['content-type'] ?? mailwebhook_header_main_value($headers['content-type'] ?? 'text/plain')));
        if (str_starts_with($contentType, 'multipart/')) {
            continue;
        }
        if (!isset($data['starting-pos-body'])) {
            continue;
        }
        $start = (int) $data['starting-pos-body'];
        $end = (int) ($data['ending-pos-body'] ?? $data['ending-pos'] ?? strlen($rawBytes));
        if ($end < $start) {
            continue;
        }
        $encodedBody = substr($rawBytes, $start, $end - $start);
        mailwebhook_process_mime_leaf($result, $headers, $contentType, $encodedBody);
    }

    if (function_exists('mailparse_msg_free')) {
        mailparse_msg_free($message);
    }
    return $result;
}

function mailwebhook_parse_mime_fallback(string $rawBytes): array
{
    [$headers, $body] = mailwebhook_split_headers_body($rawBytes);
    $result = [
        'headers' => $headers,
        'text_body' => '',
        'html_body' => '',
        'attachments' => [],
    ];
    mailwebhook_parse_mime_fallback_part($result, $headers, $body);
    return $result;
}

function mailwebhook_parse_mime_fallback_part(array &$result, array $headers, string $body): void
{
    $contentTypeHeader = $headers['content-type'] ?? 'text/plain';
    $contentType = strtolower(mailwebhook_header_main_value($contentTypeHeader));
    $params = mailwebhook_header_params($contentTypeHeader);

    if (str_starts_with($contentType, 'multipart/') && isset($params['boundary'])) {
        foreach (mailwebhook_split_multipart($body, $params['boundary']) as $partRaw) {
            [$partHeaders, $partBody] = mailwebhook_split_headers_body($partRaw);
            mailwebhook_parse_mime_fallback_part($result, $partHeaders, $partBody);
        }
        return;
    }

    mailwebhook_process_mime_leaf($result, $headers, $contentType, $body);
}

function mailwebhook_process_mime_leaf(array &$result, array $headers, string $contentType, string $encodedBody): void
{
    $contentTypeHeader = $headers['content-type'] ?? $contentType;
    $contentType = strtolower(mailwebhook_header_main_value($contentTypeHeader));
    $transfer = strtolower(trim((string) ($headers['content-transfer-encoding'] ?? '')));
    $decodedBytes = mailwebhook_decode_transfer_encoding($encodedBody, $transfer);
    $filename = mailwebhook_extract_attachment_filename($headers);
    $disposition = strtolower(mailwebhook_header_main_value($headers['content-disposition'] ?? ''));
    $contentId = isset($headers['content-id']) ? trim((string) $headers['content-id'], "<> \t\r\n") : null;

    if ($filename !== null || $disposition === 'attachment') {
        $result['attachments'][] = [
            'filename' => $filename ?? 'attachment',
            'content_type' => $contentType,
            'content_id' => $contentId,
            'disposition' => $disposition !== '' ? $disposition : null,
            'bytes' => $decodedBytes,
        ];
        return;
    }

    if ($contentType === 'text/plain') {
        $result['text_body'] = mailwebhook_join_body($result['text_body'], mailwebhook_decode_text_part($decodedBytes, $contentTypeHeader));
        return;
    }
    if ($contentType === 'text/html') {
        $result['html_body'] = mailwebhook_join_body($result['html_body'], mailwebhook_decode_text_part($decodedBytes, $contentTypeHeader));
    }
}

function mailwebhook_join_body(string $current, string $next): string
{
    if ($next === '') {
        return $current;
    }
    if ($current === '') {
        return $next;
    }
    return rtrim($current) . "\n\n" . ltrim($next);
}

function mailwebhook_decode_transfer_encoding(string $body, string $encoding): string
{
    return match ($encoding) {
        'base64' => base64_decode(preg_replace('/\s+/', '', $body) ?? $body, true) ?: '',
        'quoted-printable' => quoted_printable_decode($body),
        default => $body,
    };
}

function mailwebhook_decode_text_part(string $bytes, string $contentTypeHeader): string
{
    $params = mailwebhook_header_params($contentTypeHeader);
    $charset = $params['charset'] ?? 'UTF-8';
    if (strcasecmp($charset, 'UTF-8') === 0 || strcasecmp($charset, 'US-ASCII') === 0) {
        return rtrim($bytes);
    }
    if (function_exists('mb_convert_encoding')) {
        $converted = @mb_convert_encoding($bytes, 'UTF-8', $charset);
        if ($converted !== false) {
            return rtrim($converted);
        }
    }
    $converted = @iconv($charset, 'UTF-8//IGNORE', $bytes);
    return rtrim($converted !== false ? $converted : $bytes);
}

function mailwebhook_split_headers_body(string $raw): array
{
    $pos = strpos($raw, "\r\n\r\n");
    $separatorLen = 4;
    if ($pos === false) {
        $pos = strpos($raw, "\n\n");
        $separatorLen = 2;
    }
    if ($pos === false) {
        return [mailwebhook_parse_raw_headers($raw), ''];
    }
    return [
        mailwebhook_parse_raw_headers(substr($raw, 0, $pos)),
        substr($raw, $pos + $separatorLen),
    ];
}

function mailwebhook_parse_raw_headers(string $rawHeaders): array
{
    $headers = [];
    $current = null;
    foreach (preg_split('/\r\n|\n|\r/', $rawHeaders) ?: [] as $line) {
        if ($line === '') {
            continue;
        }
        if (($line[0] === ' ' || $line[0] === "\t") && $current !== null) {
            $headers[$current] .= ' ' . trim($line);
            continue;
        }
        $pos = strpos($line, ':');
        if ($pos === false) {
            continue;
        }
        $current = strtolower(trim(substr($line, 0, $pos)));
        $value = trim(substr($line, $pos + 1));
        if (isset($headers[$current])) {
            $headers[$current] .= "\n" . $value;
        } else {
            $headers[$current] = $value;
        }
    }
    return $headers;
}

function mailwebhook_normalize_headers(array $headers): array
{
    $normalized = [];
    foreach ($headers as $name => $value) {
        $normalized[strtolower((string) $name)] = is_array($value) ? implode("\n", $value) : (string) $value;
    }
    return $normalized;
}

function mailwebhook_split_multipart(string $body, string $boundary): array
{
    $parts = [];
    $delimiter = '--' . $boundary;
    foreach (explode($delimiter, $body) as $segment) {
        $segment = ltrim($segment, "\r\n");
        if ($segment === '' || str_starts_with($segment, '--')) {
            continue;
        }
        $parts[] = rtrim($segment, "\r\n");
    }
    return $parts;
}

function mailwebhook_extract_attachment_filename(array $headers): ?string
{
    foreach (['content-disposition', 'content-type'] as $headerName) {
        if (!isset($headers[$headerName])) {
            continue;
        }
        $params = mailwebhook_header_params((string) $headers[$headerName]);
        $filename = $params['filename'] ?? $params['name'] ?? null;
        if ($filename !== null && $filename !== '') {
            return mailwebhook_decode_header_value($filename);
        }
    }
    return null;
}

function mailwebhook_header_main_value(string $header): string
{
    $parts = mailwebhook_split_header_segments($header);
    return strtolower(trim($parts[0] ?? ''));
}

function mailwebhook_header_params(string $header): array
{
    $segments = mailwebhook_split_header_segments($header);
    array_shift($segments);
    $params = [];
    foreach ($segments as $segment) {
        $pos = strpos($segment, '=');
        if ($pos === false) {
            continue;
        }
        $name = strtolower(trim(substr($segment, 0, $pos)));
        $value = trim(substr($segment, $pos + 1));
        $value = trim($value, "\"'");
        if (str_ends_with($name, '*')) {
            $name = substr($name, 0, -1);
            $value = mailwebhook_decode_rfc2231_value($value);
        } else {
            $value = mailwebhook_decode_header_value($value);
        }
        $params[$name] = $value;
    }
    return $params;
}

function mailwebhook_split_header_segments(string $header): array
{
    $segments = [];
    $buffer = '';
    $inQuote = false;
    $length = strlen($header);
    for ($i = 0; $i < $length; $i++) {
        $char = $header[$i];
        if ($char === '"' && ($i === 0 || $header[$i - 1] !== '\\')) {
            $inQuote = !$inQuote;
        }
        if ($char === ';' && !$inQuote) {
            $segments[] = trim($buffer);
            $buffer = '';
            continue;
        }
        $buffer .= $char;
    }
    $segments[] = trim($buffer);
    return $segments;
}

function mailwebhook_decode_header_value(string $value): string
{
    if (str_contains($value, '=?')) {
        $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        if ($decoded === false && function_exists('mb_decode_mimeheader')) {
            $decoded = @mb_decode_mimeheader($value);
        }
        if ($decoded !== false && $decoded !== '') {
            return trim(preg_replace('/[ \t\r\n]+/', ' ', $decoded) ?? $decoded);
        }
    }
    return trim(preg_replace('/[ \t\r\n]+/', ' ', $value) ?? $value);
}

function mailwebhook_decode_rfc2231_value(string $value): string
{
    if (preg_match("/^([^']*)'[^']*'(.*)$/", $value, $matches)) {
        $charset = $matches[1] !== '' ? $matches[1] : 'UTF-8';
        $decoded = rawurldecode($matches[2]);
        if (function_exists('mb_convert_encoding')) {
            $converted = @mb_convert_encoding($decoded, 'UTF-8', $charset);
            if ($converted !== false) {
                return $converted;
            }
        }
        $converted = @iconv($charset, 'UTF-8//IGNORE', $decoded);
        return $converted !== false ? $converted : $decoded;
    }
    return rawurldecode($value);
}

function mailwebhook_sanitize_attachment_filename(string $filename): string
{
    $decoded = mailwebhook_decode_header_value($filename);
    $decoded = str_replace(['\\', '/'], '_', $decoded);
    $decoded = preg_replace('/[\x00-\x1F\x7F]+/u', '', $decoded) ?? $decoded;
    $decoded = preg_replace('/\s+/u', ' ', $decoded) ?? $decoded;
    $decoded = trim($decoded, " ._\t\r\n");
    while (str_contains($decoded, '..')) {
        $decoded = str_replace('..', '.', $decoded);
    }
    return $decoded !== '' ? $decoded : 'attachment';
}
