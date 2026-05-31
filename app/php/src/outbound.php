<?php
declare(strict_types=1);

function mailwebhook_enabled_sender_mailboxes(): array
{
    $stmt = mailwebhook_pdo()->query(
        'SELECT address, display_name
           FROM mailboxes
          WHERE enabled = 1
          ORDER BY address'
    );
    return $stmt->fetchAll();
}

function mailwebhook_first_sender_address(array $senders): string
{
    return isset($senders[0]['address']) ? (string) $senders[0]['address'] : '';
}

function mailwebhook_extract_email_address(string $value): ?string
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    if (preg_match('/<([^>]+)>/', $value, $matches) === 1) {
        $value = trim($matches[1]);
    }
    $value = trim($value, " \t\n\r\0\x0B\"'");
    return filter_var($value, FILTER_VALIDATE_EMAIL) ? strtolower($value) : null;
}

function mailwebhook_parse_address_list(string $value): array
{
    $addresses = [];
    if (function_exists('mailparse_rfc822_parse_addresses')) {
        $parsed = mailparse_rfc822_parse_addresses($value);
        if (is_array($parsed)) {
            foreach ($parsed as $row) {
                $address = mailwebhook_extract_email_address((string) ($row['address'] ?? ''));
                if ($address !== null) {
                    $addresses[$address] = $address;
                }
            }
        }
    }

    if (!$addresses) {
        foreach (preg_split('/,|;/', $value) ?: [] as $part) {
            $address = mailwebhook_extract_email_address($part);
            if ($address !== null) {
                $addresses[$address] = $address;
            }
        }
    }

    return array_values($addresses);
}

function mailwebhook_sender_is_allowed(string $from, array $senders): bool
{
    foreach ($senders as $sender) {
        if (strcasecmp((string) ($sender['address'] ?? ''), $from) === 0) {
            return true;
        }
    }
    return false;
}

function mailwebhook_reply_compose_values(array $mail, array $senderMailboxes): array
{
    $sender = mailwebhook_first_sender_address($senderMailboxes);
    $recipientAddresses = mailwebhook_parse_address_list((string) ($mail['envelope_to'] ?? ''));
    foreach ($recipientAddresses as $address) {
        if (mailwebhook_sender_is_allowed($address, $senderMailboxes)) {
            $sender = $address;
            break;
        }
    }

    $replyTo = mailwebhook_parse_address_list((string) ($mail['reply_to'] ?? ''));
    if (!$replyTo) {
        $replyTo = mailwebhook_parse_address_list((string) ($mail['envelope_from'] ?? ''));
    }

    $subject = trim((string) ($mail['subject'] ?? ''));
    if ($subject !== '' && preg_match('/^\s*re\s*:/i', $subject) !== 1) {
        $subject = 'Re: ' . $subject;
    }

    $messageId = trim((string) ($mail['message_id'] ?? ''));
    $references = trim((string) ($mail['references_header'] ?? ''));
    if ($messageId !== '') {
        $references = trim($references . ' ' . $messageId);
    }

    $textBody = trim((string) ($mail['text_body'] ?? ''));
    $quotedText = '';
    if ($textBody !== '') {
        $quotedLines = array_map(static fn(string $line): string => '> ' . $line, preg_split('/\R/', $textBody) ?: []);
        $quotedText = "\n\n" . implode("\n", $quotedLines);
    }

    $htmlBody = trim((string) ($mail['html_body'] ?? ''));
    $quotedHtml = '';
    if ($htmlBody !== '') {
        $quotedHtml = '<p></p><blockquote>' . mailwebhook_sanitize_email_html($htmlBody) . '</blockquote>';
    }

    return [
        'from' => $sender,
        'to' => implode(', ', $replyTo),
        'cc' => '',
        'bcc' => '',
        'subject' => $subject,
        'text_body' => $quotedText,
        'html_body' => $quotedHtml,
        'in_reply_to' => $messageId,
        'references_header' => $references,
    ];
}

function mailwebhook_blank_compose_values(array $senderMailboxes): array
{
    return [
        'from' => mailwebhook_first_sender_address($senderMailboxes),
        'to' => '',
        'cc' => '',
        'bcc' => '',
        'subject' => '',
        'text_body' => '',
        'html_body' => '',
        'in_reply_to' => '',
        'references_header' => '',
    ];
}

function mailwebhook_compose_values_from_draft(array $draft, array $senderMailboxes): array
{
    $values = mailwebhook_blank_compose_values($senderMailboxes);
    $values['from'] = (string) ($draft['envelope_from'] ?? $values['from']);
    $values['to'] = (string) ($draft['header_to'] ?? $draft['envelope_to'] ?? '');
    $values['cc'] = (string) ($draft['cc'] ?? '');
    $values['bcc'] = '';
    $values['subject'] = (string) ($draft['subject'] ?? '');
    $values['text_body'] = (string) ($draft['text_body'] ?? '');
    $values['html_body'] = (string) ($draft['html_body'] ?? '');
    $values['in_reply_to'] = (string) ($draft['in_reply_to'] ?? '');
    $values['references_header'] = (string) ($draft['references_header'] ?? '');
    return $values;
}

function mailwebhook_compose_values_from_post(array $post, array $senderMailboxes): array
{
    $values = mailwebhook_blank_compose_values($senderMailboxes);
    foreach (['from', 'to', 'cc', 'bcc', 'subject', 'text_body', 'html_body', 'in_reply_to', 'references_header'] as $key) {
        if (isset($post[$key])) {
            $values[$key] = trim((string) $post[$key]);
        }
    }
    if ($values['text_body'] === '' && trim($values['html_body']) !== '') {
        $values['text_body'] = mailwebhook_plain_text_from_html($values['html_body']);
    }
    return $values;
}

function mailwebhook_plain_text_from_html(string $html): string
{
    $text = preg_replace('/<\s*br\s*\/?\s*>/i', "\n", $html) ?? $html;
    $text = preg_replace('/<\s*\/\s*(p|div|h[1-6]|blockquote|li|tr)\s*>/i', "\n\n", $text) ?? $text;
    $text = preg_replace('/<\s*li\b[^>]*>/i', '- ', $text) ?? $text;
    $text = preg_replace('/<\s*\/\s*(td|th)\s*>/i', "\t", $text) ?? $text;
    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
    $text = preg_replace("/\n[ \t]+/", "\n", $text) ?? $text;
    $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
    return trim($text);
}

function mailwebhook_encode_mime_header(string $value): string
{
    $value = str_replace(["\r", "\n"], '', $value);
    if ($value === '') {
        return '';
    }
    if (preg_match('/[^\x20-\x7E]/', $value) !== 1) {
        return $value;
    }
    if (function_exists('mb_encode_mimeheader')) {
        return mb_encode_mimeheader($value, 'UTF-8', 'B', "\r\n");
    }
    return '=?UTF-8?B?' . base64_encode($value) . '?=';
}

function mailwebhook_fold_header(string $name, string $value): string
{
    return $name . ': ' . str_replace(["\r", "\n"], '', $value) . "\r\n";
}

function mailwebhook_format_address_header(array $addresses): string
{
    return implode(', ', array_map(static fn(string $address): string => str_replace(["\r", "\n"], '', $address), $addresses));
}

function mailwebhook_build_text_part(string $contentType, string $body): string
{
    return "Content-Type: {$contentType}; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: 8bit\r\n\r\n"
        . str_replace(["\r\n", "\r"], "\n", $body) . "\r\n";
}

function mailwebhook_build_message_body(string $textBody, string $htmlBody, string $boundaryPrefix, array $inlineAttachments = []): array
{
    if ($htmlBody !== '' && $inlineAttachments) {
        $relatedBoundary = $boundaryPrefix . '-rel';
        if ($textBody !== '') {
            $alternativeBoundary = $boundaryPrefix . '-alt';
            $rootBody = "Content-Type: multipart/alternative; boundary=\"{$alternativeBoundary}\"\r\n\r\n"
                . "--{$alternativeBoundary}\r\n"
                . mailwebhook_build_text_part('text/plain', $textBody)
                . "--{$alternativeBoundary}\r\n"
                . mailwebhook_build_text_part('text/html', $htmlBody)
                . "--{$alternativeBoundary}--\r\n";
            $relatedType = 'multipart/alternative';
        } else {
            $rootBody = mailwebhook_build_text_part('text/html', $htmlBody);
            $relatedType = 'text/html';
        }

        $relatedBody = "Content-Type: multipart/related; boundary=\"{$relatedBoundary}\"; type=\"{$relatedType}\"\r\n\r\n"
            . "--{$relatedBoundary}\r\n"
            . $rootBody;
        foreach ($inlineAttachments as $attachment) {
            $relatedBody .= "--{$relatedBoundary}\r\n" . mailwebhook_build_attachment_part($attachment, 'inline');
        }
        $relatedBody .= "--{$relatedBoundary}--\r\n";

        return ['content_type' => "multipart/related; boundary=\"{$relatedBoundary}\"; type=\"{$relatedType}\"", 'body' => $relatedBody, 'is_multipart' => true];
    }

    if ($textBody !== '' && $htmlBody !== '') {
        $boundary = $boundaryPrefix . '-alt';
        $body = "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n\r\n"
            . "--{$boundary}\r\n"
            . mailwebhook_build_text_part('text/plain', $textBody)
            . "--{$boundary}\r\n"
            . mailwebhook_build_text_part('text/html', $htmlBody)
            . "--{$boundary}--\r\n";
        return ['content_type' => "multipart/alternative; boundary=\"{$boundary}\"", 'body' => $body, 'is_multipart' => true];
    }

    if ($htmlBody !== '') {
        return ['content_type' => 'text/html; charset=UTF-8', 'body' => mailwebhook_build_text_part('text/html', $htmlBody), 'is_multipart' => false];
    }

    return ['content_type' => 'text/plain; charset=UTF-8', 'body' => mailwebhook_build_text_part('text/plain', $textBody), 'is_multipart' => false];
}

function mailwebhook_attachment_disposition_header(string $filename, string $disposition = 'attachment'): string
{
    $encoded = rawurlencode($filename);
    $ascii = preg_match('/^[\x20-\x7E]+$/', $filename) === 1 ? addcslashes($filename, "\\\"") : 'attachment';
    $disposition = $disposition === 'inline' ? 'inline' : 'attachment';
    return "Content-Disposition: {$disposition}; filename=\"{$ascii}\"; filename*=UTF-8''{$encoded}\r\n";
}

function mailwebhook_normalize_content_id(?string $contentId): string
{
    $contentId = trim((string) $contentId);
    $contentId = preg_replace('/^cid:/i', '', $contentId) ?? $contentId;
    $contentId = trim($contentId, " \t\n\r\0\x0B<>");
    $contentId = preg_replace('/[^A-Za-z0-9._%+\-@]/', '', $contentId) ?? '';
    return $contentId;
}

function mailwebhook_build_attachment_part(array $attachment, ?string $forcedDisposition = null): string
{
    $filename = mailwebhook_sanitize_attachment_filename((string) ($attachment['filename'] ?? 'attachment'));
    $contentType = trim((string) ($attachment['content_type'] ?? 'application/octet-stream')) ?: 'application/octet-stream';
    $bytes = (string) ($attachment['bytes'] ?? '');
    $disposition = $forcedDisposition ?? (string) ($attachment['disposition'] ?? 'attachment');
    $contentId = mailwebhook_normalize_content_id($attachment['content_id'] ?? null);

    $part = "Content-Type: {$contentType}\r\n";
    if ($disposition === 'inline' && $contentId !== '') {
        $part .= "Content-ID: <{$contentId}>\r\n";
    }
    $part .= mailwebhook_attachment_disposition_header($filename, $disposition);
    $part .= "Content-Transfer-Encoding: base64\r\n\r\n";
    $part .= chunk_split(base64_encode($bytes), 76, "\r\n") . "\r\n";
    return $part;
}

function mailwebhook_split_inline_attachments(array $attachments): array
{
    $inline = [];
    $regular = [];
    foreach ($attachments as $attachment) {
        $isInline = (string) ($attachment['disposition'] ?? '') === 'inline'
            && mailwebhook_normalize_content_id($attachment['content_id'] ?? null) !== '';
        if ($isInline) {
            $inline[] = $attachment;
        } else {
            $regular[] = $attachment;
        }
    }
    return [$inline, $regular];
}

function mailwebhook_build_outbound_mime(array $message, array $attachments): string
{
    $from = (string) ($message['from'] ?? '');
    $to = array_values($message['to'] ?? []);
    $cc = array_values($message['cc'] ?? []);
    $subject = (string) ($message['subject'] ?? '');
    $textBody = (string) ($message['text_body'] ?? '');
    $htmlBody = (string) ($message['html_body'] ?? '');
    $messageId = (string) ($message['message_id'] ?? '');

    $headers = '';
    $headers .= mailwebhook_fold_header('Date', (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::RFC2822));
    $headers .= mailwebhook_fold_header('From', $from);
    if ($to) {
        $headers .= mailwebhook_fold_header('To', mailwebhook_format_address_header($to));
    }
    if ($cc) {
        $headers .= mailwebhook_fold_header('Cc', mailwebhook_format_address_header($cc));
    }
    $headers .= mailwebhook_fold_header('Subject', mailwebhook_encode_mime_header($subject));
    if ($messageId !== '') {
        $headers .= mailwebhook_fold_header('Message-ID', $messageId);
    }
    if (trim((string) ($message['in_reply_to'] ?? '')) !== '') {
        $headers .= mailwebhook_fold_header('In-Reply-To', (string) $message['in_reply_to']);
    }
    if (trim((string) ($message['references_header'] ?? '')) !== '') {
        $headers .= mailwebhook_fold_header('References', (string) $message['references_header']);
    }
    $headers .= "MIME-Version: 1.0\r\n";

    $boundaryPrefix = 'yamails-' . bin2hex(random_bytes(10));
    [$inlineAttachments, $regularAttachments] = mailwebhook_split_inline_attachments($attachments);
    $messageBody = mailwebhook_build_message_body($textBody, $htmlBody, $boundaryPrefix, $inlineAttachments);
    if (!$regularAttachments) {
        if ($messageBody['is_multipart']) {
            $headers .= 'Content-Type: ' . $messageBody['content_type'] . "\r\n\r\n";
            return $headers . preg_replace('/^Content-Type: .*?\r\n\r\n/s', '', $messageBody['body'], 1);
        }
        return $headers . $messageBody['body'];
    }

    $mixedBoundary = $boundaryPrefix . '-mixed';
    $mime = $headers . "Content-Type: multipart/mixed; boundary=\"{$mixedBoundary}\"\r\n\r\n";
    $mime .= "--{$mixedBoundary}\r\n" . $messageBody['body'];

    foreach ($regularAttachments as $attachment) {
        $mime .= "--{$mixedBoundary}\r\n";
        $mime .= mailwebhook_build_attachment_part($attachment, 'attachment');
    }
    $mime .= "--{$mixedBoundary}--\r\n";
    return $mime;
}

function mailwebhook_message_id_for_sender(string $from): string
{
    $domain = 'localhost';
    $parts = explode('@', $from, 2);
    if (count($parts) === 2 && $parts[1] !== '') {
        $domain = $parts[1];
    } elseif (($configDomain = mailwebhook_db_config()['MAIL_DOMAIN'] ?? '') !== '') {
        $domain = (string) $configDomain;
    }
    return '<' . bin2hex(random_bytes(16)) . '@' . $domain . '>';
}

function mailwebhook_read_uploaded_attachments(array $files): array
{
    return mailwebhook_read_uploaded_file_group($files, 'attachments', 'attachment');
}

function mailwebhook_read_uploaded_inline_images(array $files, string $htmlBody, mixed $cidJson): array
{
    $cidRows = json_decode((string) $cidJson, true);
    if (!is_array($cidRows)) {
        $cidRows = [];
    }
    $attachments = mailwebhook_read_uploaded_file_group($files, 'inline_images', 'inline', $cidRows);
    $referenced = [];
    if (preg_match_all('/\bsrc\s*=\s*(["\'])cid:([^"\']+)\1/i', $htmlBody, $matches)) {
        foreach ($matches[2] as $cid) {
            $normalized = mailwebhook_normalize_content_id($cid);
            if ($normalized !== '') {
                $referenced[$normalized] = true;
            }
        }
    }

    return array_values(array_filter(
        $attachments,
        static fn(array $attachment): bool => isset($referenced[mailwebhook_normalize_content_id($attachment['content_id'] ?? null)])
    ));
}

function mailwebhook_read_uploaded_file_group(array $files, string $field, string $disposition, array $cidRows = []): array
{
    $upload = $files[$field] ?? null;
    if (!is_array($upload) || !isset($upload['name'])) {
        return [];
    }

    $names = is_array($upload['name']) ? $upload['name'] : [$upload['name']];
    $types = is_array($upload['type']) ? $upload['type'] : [$upload['type'] ?? 'application/octet-stream'];
    $tmpNames = is_array($upload['tmp_name']) ? $upload['tmp_name'] : [$upload['tmp_name'] ?? ''];
    $errors = is_array($upload['error']) ? $upload['error'] : [$upload['error'] ?? UPLOAD_ERR_NO_FILE];
    $sizes = is_array($upload['size']) ? $upload['size'] : [$upload['size'] ?? 0];
    $maxBytes = (int) (mailwebhook_db_config()['MAX_OUTBOUND_UPLOAD_BYTES'] ?? 10485760);

    $attachments = [];
    $total = 0;
    foreach ($names as $index => $name) {
        $error = (int) ($errors[$index] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new RuntimeException('附件上传失败');
        }
        $size = (int) ($sizes[$index] ?? 0);
        $total += $size;
        if ($total > $maxBytes) {
            throw new RuntimeException('附件总大小超过限制');
        }
        $tmpName = (string) ($tmpNames[$index] ?? '');
        $bytes = @file_get_contents($tmpName);
        if ($bytes === false) {
            throw new RuntimeException('无法读取上传附件');
        }
        $contentType = (string) ($types[$index] ?? 'application/octet-stream');
        $contentId = null;
        if ($disposition === 'inline') {
            if (!str_starts_with(strtolower($contentType), 'image/')) {
                throw new RuntimeException('内联图片只能上传图片文件');
            }
            $row = is_array($cidRows[$index] ?? null) ? $cidRows[$index] : [];
            $contentId = mailwebhook_normalize_content_id((string) ($row['cid'] ?? ''));
            if ($contentId === '') {
                $contentId = 'img-' . bin2hex(random_bytes(12)) . '@yamails.local';
            }
        }
        $attachments[] = [
            'filename' => (string) $name,
            'content_type' => $contentType,
            'bytes' => $bytes,
            'content_id' => $contentId,
            'disposition' => $disposition,
        ];
    }
    return $attachments;
}

function mailwebhook_outbound_payload(array $values, array $to, array $cc, array $bcc): array
{
    return [
        'from' => $values['from'],
        'to' => $to,
        'cc' => $cc,
        'bcc' => $bcc,
        'subject' => $values['subject'],
        'text_body' => $values['text_body'],
        'html_body' => $values['html_body'],
        'message_id' => mailwebhook_message_id_for_sender($values['from']),
        'in_reply_to' => $values['in_reply_to'],
        'references_header' => $values['references_header'],
    ];
}

function mailwebhook_store_outbound_message(array $values, array $recipients, array $attachments, string $box, string $status, ?string $mime): int
{
    $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
    $payload = [
        'mail_direction' => 'outbound',
        'mail_box' => $box,
        'mail_status' => $status,
        'received_at' => $now,
        'sent_at' => $box === 'sent' ? $now : null,
        'envelope_from' => $values['from'],
        'envelope_to' => implode(', ', $recipients),
        'header_from' => $values['from'],
        'header_to' => $values['to'],
        'cc' => $values['cc'],
        'reply_to' => null,
        'subject' => $values['subject'],
        'text_body' => $values['text_body'],
        'html_body' => $values['html_body'],
        'message_id' => $values['message_id'] ?? mailwebhook_message_id_for_sender($values['from']),
        'in_reply_to' => $values['in_reply_to'] !== '' ? $values['in_reply_to'] : null,
        'references_header' => $values['references_header'] !== '' ? $values['references_header'] : null,
        'date_header' => $box === 'sent' ? $now : null,
        'raw_size' => $mime !== null ? strlen($mime) : 0,
        'raw_sha256' => hash('sha256', $box . ':' . bin2hex(random_bytes(16)) . ':' . (string) $mime),
        'headers_json' => json_encode([
            'from' => $values['from'],
            'to' => $values['to'],
            'cc' => $values['cc'],
            'message-id' => $values['message_id'] ?? null,
            'in-reply-to' => $values['in_reply_to'] ?: null,
            'references' => $values['references_header'] ?: null,
            'status' => $status,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'worker_payload_json' => json_encode(['source' => 'dashboard-compose'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'has_attachments' => count($attachments) > 0 ? 1 : 0,
        'attachments_count' => count($attachments),
    ];

    $pdo = mailwebhook_pdo();
    $pdo->beginTransaction();
    $attachmentDir = null;
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO inbounds (
                mail_direction, mail_box, mail_status, received_at, sent_at,
                envelope_from, envelope_to, header_from, header_to, cc, reply_to, subject,
                text_body, html_body, message_id, in_reply_to, references_header, date_header,
                raw_size, raw_sha256, headers_json, worker_payload_json, has_attachments, attachments_count
            ) VALUES (
                :mail_direction, :mail_box, :mail_status, :received_at, :sent_at,
                :envelope_from, :envelope_to, :header_from, :header_to, :cc, :reply_to, :subject,
                :text_body, :html_body, :message_id, :in_reply_to, :references_header, :date_header,
                :raw_size, :raw_sha256, :headers_json, :worker_payload_json, :has_attachments, :attachments_count
            )'
        );
        $stmt->execute($payload);
        $id = (int) $pdo->lastInsertId();
        $attachmentDir = mailwebhook_store_attachments($pdo, $id, $attachments);
        $pdo->commit();
        return $id;
    } catch (Throwable $exc) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        mailwebhook_cleanup_dir($attachmentDir);
        throw $exc;
    }
}

function mailwebhook_send_mime_via_sendmail(string $from, string $mime): void
{
    $path = (string) (mailwebhook_db_config()['SENDMAIL_PATH'] ?? '/usr/sbin/sendmail');
    $cmd = escapeshellarg($path) . ' -t -i -f ' . escapeshellarg($from);
    $proc = proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('无法启动发信程序');
    }
    fwrite($pipes[0], $mime);
    fclose($pipes[0]);
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0) {
        throw new RuntimeException(trim($stderr) !== '' ? trim($stderr) : '发信程序返回失败');
    }
}
