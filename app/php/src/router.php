<?php
declare(strict_types=1);

function mailwebhook_handle_http_request(): never
{
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $inboundPath = mailwebhook_env('WEBHOOK_PATH', '/email/inbound');
    if ($path === $inboundPath) {
        mailwebhook_handle_inbound();
    }
    if ($path === '/email/admin/mailboxes' || str_starts_with($path, '/email/admin/mailboxes/')) {
        mailwebhook_handle_mailboxes_admin($path);
    }
    if ($path === '/' || $path === '/inbounds') {
        if ($path === '/') {
            header('location: /inbounds', true, 302);
            exit;
        }
        mailwebhook_handle_inbounds_index();
    }
    if (preg_match('#^/inbounds/(\d+)$#', $path, $matches)) {
        mailwebhook_handle_inbound_detail((int) $matches[1]);
    }
    if ($path === '/compose') {
        mailwebhook_handle_compose();
    }
    if ($path === '/attachments') {
        mailwebhook_handle_attachments_index();
    }
    if (preg_match('#^/attachments/(\d+)/download$#', $path, $matches)) {
        mailwebhook_handle_attachment_download((int) $matches[1]);
    }
    if ($path === '/mailboxes') {
        mailwebhook_handle_mailboxes_index();
    }
    if ($path === '/settings') {
        mailwebhook_handle_settings();
    }
    mailwebhook_reject(404, 'not found');
}
