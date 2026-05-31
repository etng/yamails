<?php
declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

/*
 * Inbound-email webhook receiver for Cloudflare Email Workers.
 *
 * HTTP routes:
 *   POST   /email/inbound                 Receive signed worker payloads.
 *   GET    /email/admin/mailboxes         List configured work mailboxes.
 *   POST   /email/admin/mailboxes         Upsert a work mailbox.
 *   PATCH  /email/admin/mailboxes/{addr}  Update mailbox metadata.
 *   DELETE /email/admin/mailboxes/{addr}  Disable a mailbox.
 *   GET    /inbounds                      Browse inbound mail.
 *   GET    /inbounds/{id}                 View one inbound mail.
 *   GET    /attachments                   Browse attachment records.
 *   GET    /attachments/{id}/download     Download attachment via Nginx X-Accel.
 *   GET    /mailboxes                     Browse mailbox records.
 *   GET    /settings                      Browse dashboard settings.
 *   POST   /settings                      Update dashboard settings.
 */

if (PHP_SAPI !== 'cli') {
    try {
        mailwebhook_handle_http_request();
    } catch (Throwable $exc) {
        openlog('yamails', LOG_PID, LOG_MAIL);
        syslog(LOG_ERR, 'mail webhook failed: ' . $exc->getMessage());
        closelog();
        mailwebhook_reject(500, 'internal server error');
    }
}
