# yamails

[中文](README.md) | English

`yamails` means **Yet Another Mail System**. It is a small inbound-mail system for teams that want to receive messages at work addresses, process them through a webhook, store readable content and attachments, and browse them from a simple web console.

The project is intentionally modest:

- no public SMTP receiving service to maintain;
- no mail queue or spam-filter stack on your own host;
- no full raw MIME blobs stored in MySQL;
- PHP-FPM + MySQL + Nginx, keeping deployment and troubleshooting direct;
- Cloudflare Email Routing and an Email Worker turn inbound mail into signed HTTPS webhook calls.


## Features

- Receive inbound mail through Cloudflare Email Routing and Email Workers.
- Verify webhook requests with HMAC signatures.
- Parse MIME messages into subject, headers, text body, HTML body, and attachments.
- Store attachment files on the filesystem and mail / attachment metadata in MySQL.
- Browse inbound messages with pagination, filters, sorting, and readable HTML / text / source modes.
- Compose mail, reply, save drafts, and browse sent messages from the dashboard; drafts and sent mail reuse the same message table with box/status fields.
- Compose rich HTML bodies, derive plain-text bodies automatically, insert CID inline images, upload multiple attachments, and choose a sender identity.
- Browse attachments with pagination, search, and Nginx accelerated downloads.
- Manage and browse work mailboxes.
- Show inbound message counts per mailbox, with direct links to filtered inbound messages.
- Configure dashboard title and display timezone from the UI.
- Keep UI copy user-facing, without exposing server paths or internal configuration details.

## Repository Layout

```text
yamails/
  app/php/receiver.php              Thin PHP entrypoint that loads modules and dispatches HTTP requests
  app/php/src/bootstrap.php         Loads Composer and project modules
  app/php/src/config.php            Environment, config files, PDO, common HTTP responses
  app/php/src/inbound.php           Webhook signatures, mail storage, MIME parsing, attachment storage
  app/php/src/mailboxes.php         PSK-protected mailbox management API
  app/php/src/outbound.php          Compose, replies, MIME building, sendmail submission, draft/sent storage
  app/php/src/router.php            HTTP route dispatch
  app/php/src/dashboard/            Dashboard layout, compose, lists, details, attachments, and settings pages
  examples/php/                     PHP sendmail / SMTP sending examples
  examples/go/                      Go sendmail / SMTP sending examples
  sql/email_schema.sql              MySQL schema
  worker/email-to-webhook.mjs       Cloudflare Email Worker
  worker/wrangler.toml.example      Worker config example
  scripts/install-origin.sh         Run on the server to install the webhook origin
  scripts/install-dashboard.sh      Run on the server to install the dashboard
  scripts/mailboxes.py              Manage mailboxes and Cloudflare Email Routing rules
  scripts/remote-install.sh         Run locally to upload this checkout and invoke the remote installer
```

## Architecture

```mermaid
flowchart TD
  A["Sender<br/>user@example.net"] --> B["Cloudflare Email Routing"]
  B --> C["Email Worker<br/>raw MIME + metadata"]
  C --> D["Signed HTTPS webhook<br/>/email/inbound"]
  D --> E["PHP-FPM app"]
  E --> F["MySQL<br/>messages / mailboxes / attachment metadata"]
  E --> G["Filesystem<br/>attachment files"]
  E --> K["Postfix + OpenDKIM<br/>outbound sending"]
  H["Browser"] --> I["Nginx Basic Auth"]
  I --> E
  E --> J["Nginx internal file response<br/>attachment downloads"]
  J --> H
  K --> L["Public recipients"]

  style A fill:#d7e8ff,stroke:#6d95c7,color:#10263f
  style B fill:#fff1b8,stroke:#c99a2e,color:#332400
  style C fill:#d6f5e3,stroke:#62aa78,color:#12351f
  style D fill:#d8f3f0,stroke:#58a8a0,color:#123532
  style E fill:#e7f0ff,stroke:#6d95c7,color:#10263f
  style F fill:#f5dcff,stroke:#a879bf,color:#32183d
  style G fill:#ffe2c6,stroke:#d4853d,color:#3f220b
  style H fill:#d7e8ff,stroke:#6d95c7,color:#10263f
  style I fill:#f5dcff,stroke:#a879bf,color:#32183d
  style J fill:#e7f0ff,stroke:#6d95c7,color:#10263f
  style K fill:#ffe2c6,stroke:#d4853d,color:#3f220b
  style L fill:#d6f5e3,stroke:#62aa78,color:#12351f
```

## Request Flow

```mermaid
sequenceDiagram
  participant Sender as Sender
  participant CF as Cloudflare Email Routing
  participant Worker as Email Worker
  participant App as yamails PHP App
  participant DB as MySQL
  participant FS as Attachment Storage

  Sender->>CF: Send mail to support@example.com
  CF->>Worker: Invoke email handler
  Worker->>Worker: Check raw MIME size
  Worker->>App: POST signed JSON webhook
  App->>App: Verify HMAC and parse MIME
  App->>DB: Store message and metadata
  App->>FS: Store attachment files
  App-->>Worker: 202 Accepted
```

## Requirements

- Ubuntu 24.04 or a similar Linux host
- Nginx
- PHP-FPM 8.2+
- MySQL 8+
- Composer
- Postfix / OpenDKIM, installed by `install-origin.sh` as local-only outbound mail
- Cloudflare account with Email Routing enabled for your domain
- Wrangler CLI for Worker deployment

The install scripts are readable deployment helpers, not a package manager. Review them before running to confirm paths, domains, and permissions fit your server.

## Quick Start

Clone the project on the server, then run the server-side install scripts there:

```bash
git clone https://github.com/etng/yamails.git
cd yamails
```

Prepare a webhook secret:

```bash
openssl rand -hex 32
```

Install the webhook origin:

```bash
WEBHOOK_SECRET=replace-with-a-long-random-secret \
ROOT_DOMAIN=example.com \
WWW_DOMAIN=www.example.com \
MAIL_DOMAIN=example.com \
sudo -E scripts/install-origin.sh --yes
```

`install-origin.sh` does all of the following:

- deploys the `/email/inbound` webhook and `/email/admin/mailboxes` API;
- initializes the MySQL schema, attachment directory, webhook secret, and admin PSK;
- installs Nginx, PHP-FPM, and MySQL;
- installs Postfix and OpenDKIM, with Postfix listening only on loopback;
- generates a DKIM key and prints suggested SPF, DKIM, DMARC, and PTR/rDNS DNS records.

Install the dashboard:

```bash
UI_PASSWORD=replace-with-a-dashboard-password \
DASHBOARD_DOMAIN=mail.example.com \
sudo -E scripts/install-dashboard.sh --yes
```

If you want to trigger the install from your local machine, use the separate remote script:

```bash
HOST=root@203.0.113.10 \
WEBHOOK_SECRET=replace-with-a-long-random-secret \
ROOT_DOMAIN=example.com \
WWW_DOMAIN=www.example.com \
MAIL_DOMAIN=example.com \
scripts/remote-install.sh origin --yes

HOST=root@203.0.113.10 \
UI_PASSWORD=replace-with-a-dashboard-password \
DASHBOARD_DOMAIN=mail.example.com \
scripts/remote-install.sh dashboard --yes
```

The remote script only uploads the current checkout and runs the matching `install-*.sh` on the server. The actual installation logic remains in the server-side scripts.

Deploy the Worker:

```bash
cp worker/wrangler.toml.example worker/wrangler.toml
cd worker
wrangler secret put WEBHOOK_URL
wrangler secret put WEBHOOK_SECRET
wrangler deploy
```

Example `WEBHOOK_URL`:

```text
https://example.com/email/inbound
```

Create Email Routing rules in Cloudflare:

```text
support@example.com -> Send to Worker -> yamails-email-to-webhook
sales@example.com   -> Send to Worker -> yamails-email-to-webhook
```

You can also manage mailboxes and Cloudflare Email Routing rules with the script:

```bash
MAIL_ADMIN_PSK=replace-with-admin-psk \
MAIL_ADMIN_URL=https://example.com/email/admin/mailboxes \
MAIL_DOMAIN=example.com \
CF_WORKER=yamails-email-to-webhook \
python3 scripts/mailboxes.py add support \
  --display-name "Support" \
  --staff-name "Alice" \
  --department "Ops"

MAIL_ADMIN_PSK=replace-with-admin-psk \
MAIL_DOMAIN=example.com \
python3 scripts/mailboxes.py list

MAIL_ADMIN_PSK=replace-with-admin-psk \
MAIL_DOMAIN=example.com \
python3 scripts/mailboxes.py disable support
```

When Wrangler is logged in on the current machine, `add` creates a Cloudflare Email Routing rule by default. Use `--no-cf` to update only the database. To create missing rules for existing enabled mailboxes, run:

```bash
MAIL_ADMIN_PSK=replace-with-admin-psk \
MAIL_DOMAIN=example.com \
python3 scripts/mailboxes.py sync-cf
```

## Outbound Sending

`install-origin.sh` installs outbound mail support by default. Local programs can submit mail through `/usr/sbin/sendmail` or `127.0.0.1:25`; Postfix handles outbound delivery and OpenDKIM signs messages. Postfix listens only on loopback by default and does not expose public SMTP.

The dashboard also includes a small compose UI:

- `/compose`: compose mail with sender identity, recipients, cc, bcc, subject, rich HTML body, inline images, and attachments.
- Cc and bcc are collapsed by default and can be opened from buttons next to the sender identity.
- The compose UI defaults to rich HTML. It derives a `text/plain` body on submit, and the backend also performs the same fallback conversion.
- Rich-text images use the standard mail `cid:` pattern: HTML references `cid:...`, the image MIME part carries `Content-ID` and `Content-Disposition: inline`, and the HTML plus inline images are wrapped in `multipart/related`.
- `/inbounds?box=drafts`: drafts; open a draft detail page to continue editing it.
- `/inbounds?box=sent`: sent mail.
- The reply button on a message detail page pre-fills recipients, a `Re:` subject, `In-Reply-To`, and `References`. The project does not currently include contact management or conversation-thread views.

Saving a draft only writes to MySQL and does not call sendmail. Successful sends are stored in MySQL with attachment metadata, while attachment files remain on the filesystem.

PHP sendmail example:

```bash
MAIL_FROM=web@example.com \
MAIL_TO=user@example.net \
MAIL_SUBJECT='PHP sendmail test' \
MAIL_BODY='Hello from yamails.' \
php examples/php/sendmail.php
```

PHP SMTP example:

```bash
MAIL_FROM=web@example.com \
MAIL_TO=user@example.net \
SMTP_HOST=127.0.0.1 \
SMTP_PORT=25 \
SMTP_ENCRYPTION=none \
php examples/php/smtp.php
```

Go sendmail / SMTP examples:

```bash
MAIL_FROM=web@example.com MAIL_TO=user@example.net go run ./examples/go/sendmail
MAIL_FROM=web@example.com MAIL_TO=user@example.net SMTP_HOST=127.0.0.1 SMTP_PORT=25 SMTP_ENCRYPTION=none go run ./examples/go/smtp
```

To use a third-party SMTP relay instead, set `SMTP_HOST`, `SMTP_PORT`, `SMTP_ENCRYPTION=starttls`, `SMTP_USERNAME`, and `SMTP_PASSWORD` to the provider values.

## Configuration

Important Worker variables:

| Name | Purpose |
| --- | --- |
| `MAX_RAW_BYTES` | Maximum raw MIME size accepted by the Worker. The example uses 10 MiB. |
| `REJECT_ON_WEBHOOK_FAILURE` | Set to `1` to reject messages when the webhook returns non-2xx. |
| `FORWARD_TO_ON_FAILURE` | Optional verified backup address for webhook failures. |
| `FORWARD_TO_ON_SUCCESS` | Optional verified backup address for successful messages. |

Important app settings:

| Name | Purpose |
| --- | --- |
| `EMAIL_DB_DSN` | PDO DSN for MySQL. |
| `EMAIL_DB_USER` | Least-privileged MySQL user. |
| `EMAIL_DB_PASSWORD` | MySQL password. |
| `EMAIL_ATTACHMENT_DIR` | Attachment storage root. |
| `EMAIL_SETTINGS_FILE` | Dashboard settings file. |
| `MAIL_DOMAIN` | Default domain for mailbox APIs. |
| `MAIL_ADMIN_PSK` | Shared secret used by the mailbox management script to access the admin API. |
| `SENDMAIL_PATH` | Path called by the compose UI, defaulting to `/usr/sbin/sendmail`. |
| `MAX_OUTBOUND_UPLOAD_BYTES` | Total compose attachment limit, defaulting to `10485760`. |

## Mailbox API

The app exposes a small PSK-protected mailbox API for automation:

```text
GET    /email/admin/mailboxes
POST   /email/admin/mailboxes
PATCH  /email/admin/mailboxes/{address}
DELETE /email/admin/mailboxes/{address}
```

Dashboard users can browse mailbox records at `/mailboxes`. Each row shows the number of stored inbound messages and links directly to `/inbounds?box=inbox&to=<address>`.

## Storage Model

MySQL stores:

- mailbox records;
- message metadata; `mail_box` separates `inbox`, `drafts`, and `sent`;
- decoded subject and selected headers;
- text / HTML bodies;
- attachment metadata;
- a SHA-256 hash of the raw MIME for deduplication.

The filesystem stores attachment files. The app does not store full raw MIME in MySQL.

## Size Limits

The Worker example accepts raw MIME up to 10 MiB:

```toml
MAX_RAW_BYTES = "10485760"
```

The webhook Nginx entrypoint uses `client_max_body_size 32m` because the Worker sends base64 JSON, which is larger than the original raw MIME.

The dashboard compose entrypoint also uses `client_max_body_size 32m`. The installer sets PHP-FPM to `upload_max_filesize=12M` and `post_max_size=16M`. The app-level default total attachment limit per message is 10 MiB and can be changed with `MAX_OUTBOUND_UPLOAD_BYTES`.

## Security Notes

- Use HTTPS for the webhook.
- Keep `WEBHOOK_SECRET`, `MAIL_ADMIN_PSK`, and database passwords out of git.
- Use a least-privileged database user.
- Keep dashboard Basic Auth behind TLS.
- Keep `REJECT_ON_WEBHOOK_FAILURE=0` until you are confident the webhook is stable, or configure a backup forward address.
- Review inbound HTML sanitization settings before exposing the dashboard to broader users.

## Public Documentation Hygiene

Examples use placeholders such as `example.com` and `203.0.113.10`. Do not publish real domains, IP addresses, account IDs, personal email addresses, local paths, secrets, or provider account names in public docs, example config, or issues.

## License

MIT.
