<?php
declare(strict_types=1);

function mailwebhook_require_admin_psk(): void
{
    $expected = mailwebhook_secret('EMAIL_ADMIN_PSK', 'EMAIL_ADMIN_PSK_FILE', 'missing admin psk');
    $actual = mailwebhook_request_header('x-yamails-admin-psk');
    if ($actual === '' || !hash_equals($expected, $actual)) {
        mailwebhook_reject(401, 'invalid admin psk');
    }
}

function mailwebhook_handle_mailboxes_admin(string $path): never
{
    mailwebhook_require_admin_psk();
    $base = '/email/admin/mailboxes';
    $suffix = trim(rawurldecode(substr($path, strlen($base))), '/');
    $address = $suffix !== '' ? $suffix : null;
    $method = $_SERVER['REQUEST_METHOD'] ?? '';

    if ($method === 'GET' && $address === null) {
        mailwebhook_json_response(['ok' => true, 'mailboxes' => mailwebhook_list_mailboxes()]);
    }
    if ($method === 'POST') {
        [, $payload] = mailwebhook_read_json_body();
        if ($address !== null) {
            $payload['address'] = $address;
        }
        $row = mailwebhook_upsert_mailbox($payload);
        mailwebhook_json_response(['ok' => true, 'mailbox' => $row], 200);
    }
    if (($method === 'PATCH' || $method === 'PUT') && $address !== null) {
        [, $payload] = mailwebhook_read_json_body();
        $row = mailwebhook_update_mailbox($address, $payload);
        mailwebhook_json_response(['ok' => true, 'mailbox' => $row], 200);
    }
    if ($method === 'DELETE' && $address !== null) {
        $row = mailwebhook_update_mailbox($address, ['enabled' => false]);
        mailwebhook_json_response(['ok' => true, 'mailbox' => $row], 200);
    }

    mailwebhook_reject(405, 'method not allowed');
}

function mailwebhook_validate_mailbox_address(string $address): array
{
    $address = strtolower(trim($address));
    if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
        mailwebhook_reject(400, 'invalid mailbox address');
    }
    [$localPart, $domain] = explode('@', $address, 2);
    $expectedDomain = mailwebhook_db_config()['MAIL_DOMAIN'];
    if ($domain !== $expectedDomain) {
        mailwebhook_reject(400, "mailbox domain must be {$expectedDomain}");
    }
    return [$address, $localPart, $domain];
}

function mailwebhook_list_mailboxes(): array
{
    $stmt = mailwebhook_pdo()->query(
        'SELECT id, address, local_part, domain, display_name, staff_name, department, note,
                enabled, cf_rule_id, cf_rule_name, created_at, updated_at
           FROM mailboxes
          ORDER BY address'
    );
    return $stmt->fetchAll();
}

function mailwebhook_upsert_mailbox(array $payload): array
{
    [$address, $localPart, $domain] = mailwebhook_validate_mailbox_address((string) ($payload['address'] ?? ''));
    $values = mailwebhook_mailbox_values($payload);
    $values['address'] = $address;
    $values['local_part'] = $localPart;
    $values['domain'] = $domain;

    $stmt = mailwebhook_pdo()->prepare(
        'INSERT INTO mailboxes (
            address, local_part, domain, display_name, staff_name, department, note, enabled, cf_rule_id, cf_rule_name
        ) VALUES (
            :address, :local_part, :domain, :display_name, :staff_name, :department, :note, :enabled, :cf_rule_id, :cf_rule_name
        )
        ON DUPLICATE KEY UPDATE
            display_name = VALUES(display_name),
            staff_name = VALUES(staff_name),
            department = VALUES(department),
            note = VALUES(note),
            enabled = VALUES(enabled),
            cf_rule_id = COALESCE(VALUES(cf_rule_id), cf_rule_id),
            cf_rule_name = COALESCE(VALUES(cf_rule_name), cf_rule_name)'
    );
    $stmt->execute($values);
    return mailwebhook_get_mailbox($address);
}

function mailwebhook_update_mailbox(string $address, array $payload): array
{
    [$normalized] = mailwebhook_validate_mailbox_address($address);
    $allowed = ['display_name', 'staff_name', 'department', 'note', 'enabled', 'cf_rule_id', 'cf_rule_name'];
    $sets = [];
    $values = ['address' => $normalized];
    foreach ($allowed as $field) {
        if (!array_key_exists($field, $payload)) {
            continue;
        }
        $sets[] = "{$field} = :{$field}";
        $values[$field] = $field === 'enabled' ? (int) (bool) $payload[$field] : mailwebhook_nullable_string($payload[$field]);
    }
    if (!$sets) {
        mailwebhook_reject(400, 'no updatable fields provided');
    }
    $sql = 'UPDATE mailboxes SET ' . implode(', ', $sets) . ' WHERE address = :address';
    $stmt = mailwebhook_pdo()->prepare($sql);
    $stmt->execute($values);
    return mailwebhook_get_mailbox($normalized);
}

function mailwebhook_mailbox_values(array $payload): array
{
    return [
        'display_name' => mailwebhook_nullable_string($payload['display_name'] ?? null),
        'staff_name' => mailwebhook_nullable_string($payload['staff_name'] ?? null),
        'department' => mailwebhook_nullable_string($payload['department'] ?? null),
        'note' => mailwebhook_nullable_string($payload['note'] ?? null),
        'enabled' => array_key_exists('enabled', $payload) ? (int) (bool) $payload['enabled'] : 1,
        'cf_rule_id' => mailwebhook_nullable_string($payload['cf_rule_id'] ?? null),
        'cf_rule_name' => mailwebhook_nullable_string($payload['cf_rule_name'] ?? null),
    ];
}

function mailwebhook_nullable_string(mixed $value): ?string
{
    if ($value === null) {
        return null;
    }
    $value = trim((string) $value);
    return $value !== '' ? $value : null;
}

function mailwebhook_get_mailbox(string $address): array
{
    $stmt = mailwebhook_pdo()->prepare(
        'SELECT id, address, local_part, domain, display_name, staff_name, department, note,
                enabled, cf_rule_id, cf_rule_name, created_at, updated_at
           FROM mailboxes
          WHERE address = :address
          LIMIT 1'
    );
    $stmt->execute(['address' => $address]);
    $row = $stmt->fetch();
    if (!$row) {
        mailwebhook_reject(404, 'mailbox not found');
    }
    return $row;
}
