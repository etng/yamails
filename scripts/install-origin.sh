#!/usr/bin/env bash
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

ROOT_DOMAIN="${ROOT_DOMAIN:-example.com}"
WWW_DOMAIN="${WWW_DOMAIN:-www.${ROOT_DOMAIN}}"
WEB_ROOT="${WEB_ROOT:-/var/www/${ROOT_DOMAIN}}"
WEBHOOK_PATH="${WEBHOOK_PATH:-/email/inbound}"
MAIL_DOMAIN="${MAIL_DOMAIN:-${ROOT_DOMAIN}}"
MAIL_HOSTNAME="${MAIL_HOSTNAME:-mail.${MAIL_DOMAIN}}"
DKIM_SELECTOR="${DKIM_SELECTOR:-yamails}"
PUBLIC_IP="${PUBLIC_IP:-}"
WEBHOOK_SECRET="${WEBHOOK_SECRET:-}"
MAIL_ADMIN_PSK="${MAIL_ADMIN_PSK:-}"
CONFIG_DIR="${CONFIG_DIR:-/etc/yamails}"
DATA_DIR="${DATA_DIR:-/var/lib/yamails}"
DB_NAME="email"
DB_USER="${DB_USER:-yamails}"
ASSUME_YES="no"

usage() {
  cat <<USAGE
Usage: WEBHOOK_SECRET=... sudo -E scripts/install-origin.sh --yes

Run this script on the origin server from a yamails checkout.

Environment:
  ROOT_DOMAIN=${ROOT_DOMAIN}
  WWW_DOMAIN=${WWW_DOMAIN}
  WEB_ROOT=${WEB_ROOT}
  WEBHOOK_PATH=${WEBHOOK_PATH}
  MAIL_DOMAIN=${MAIL_DOMAIN}
  MAIL_HOSTNAME=${MAIL_HOSTNAME}
  DKIM_SELECTOR=${DKIM_SELECTOR}
  PUBLIC_IP=${PUBLIC_IP:-auto-detect}
  CONFIG_DIR=${CONFIG_DIR}
  DATA_DIR=${DATA_DIR}
  DB_USER=${DB_USER}
  WEBHOOK_SECRET=${WEBHOOK_SECRET:+[set]}
  MAIL_ADMIN_PSK=${MAIL_ADMIN_PSK:+[set]}

This installs PHP-FPM, MySQL, the webhook app, the MySQL schema, an Nginx vhost
for inbound mail webhook traffic, and outbound-only Postfix/OpenDKIM for local
sendmail or 127.0.0.1:25 SMTP submission.
USAGE
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --yes)
      ASSUME_YES="yes"
      shift
      ;;
    -h|--help)
      usage
      exit 0
      ;;
    *)
      printf 'Unknown argument: %s\n\n' "$1" >&2
      usage >&2
      exit 2
      ;;
  esac
done

if [[ -z "${WEBHOOK_SECRET}" && -f "${REPO_ROOT}/.env.mail-webhook" ]]; then
  # shellcheck disable=SC1091
  source "${REPO_ROOT}/.env.mail-webhook"
  WEBHOOK_SECRET="${WEBHOOK_SECRET:-}"
fi

if [[ -z "${MAIL_ADMIN_PSK}" && -f "${REPO_ROOT}/.env.mail-admin" ]]; then
  # shellcheck disable=SC1091
  source "${REPO_ROOT}/.env.mail-admin"
  MAIL_ADMIN_PSK="${MAIL_ADMIN_PSK:-}"
fi

if [[ -z "${MAIL_ADMIN_PSK}" ]]; then
  MAIL_ADMIN_PSK="$(openssl rand -hex 32)"
  cat > "${REPO_ROOT}/.env.mail-admin" <<EOF
MAIL_ADMIN_PSK=${MAIL_ADMIN_PSK}
MAIL_ADMIN_URL=https://${ROOT_DOMAIN}/email/admin/mailboxes
MAIL_DOMAIN=${MAIL_DOMAIN}
CF_WORKER=yamails-email-to-webhook
EOF
  chmod 600 "${REPO_ROOT}/.env.mail-admin"
  printf 'Generated %s/.env.mail-admin with a new MAIL_ADMIN_PSK.\n' "${REPO_ROOT}"
fi

if [[ -z "${WEBHOOK_SECRET}" ]]; then
  printf 'WEBHOOK_SECRET is required. Generate one with: openssl rand -hex 32\n' >&2
  exit 2
fi

if [[ "${ASSUME_YES}" != "yes" ]]; then
  cat >&2 <<NOTICE
Refusing to install without --yes.

Domains:        ${ROOT_DOMAIN}, ${WWW_DOMAIN}
Web root:       ${WEB_ROOT}
Webhook path:   ${WEBHOOK_PATH}
Mail domain:    ${MAIL_DOMAIN}
Mail hostname:  ${MAIL_HOSTNAME}
DKIM selector:  ${DKIM_SELECTOR}
Public IP:      ${PUBLIC_IP:-auto-detect}
Config dir:     ${CONFIG_DIR}
Data dir:       ${DATA_DIR}
Webhook secret: ${WEBHOOK_SECRET:+[set]}
Admin PSK:      ${MAIL_ADMIN_PSK:+[set]}

Run again with --yes after reviewing this script.
NOTICE
  exit 2
fi

section() {
  printf '\n===== %s =====\n' "$1"
}

info() {
  printf '[INFO] %s\n' "$1"
}

write_file_if_changed() {
  local path="$1"
  local mode="$2"
  local owner="$3"
  local tmp
  tmp="$(mktemp)"
  cat > "${tmp}"

  if [[ -e "${path}" ]] && cmp -s "${tmp}" "${path}"; then
    rm -f "${tmp}"
    printf '[skip] %s unchanged\n' "${path}"
    return 0
  fi

  install -D -m "${mode}" -o "${owner%%:*}" -g "${owner##*:}" "${tmp}" "${path}"
  rm -f "${tmp}"
  printf '[write] %s\n' "${path}"
}

php_fpm_sock() {
  find /run/php -maxdepth 1 -type s -name 'php*-fpm.sock' 2>/dev/null | sort -V | tail -1
}

require_root() {
  if [[ "${EUID}" -ne 0 ]]; then
    printf 'Run this script as root, for example: sudo -E %s --yes\n' "$0" >&2
    exit 2
  fi
}

install_php_app() {
  local target="$1"
  install -d -o www-data -g www-data -m 0750 "${target}"
  install -o www-data -g www-data -m 0640 "${REPO_ROOT}/app/php/receiver.php" "${target}/receiver.php"
  rm -rf "${target}/src"
  cp -a "${REPO_ROOT}/app/php/src" "${target}/src"
  chown -R www-data:www-data "${target}/src"
  find "${target}/src" -type d -exec chmod 0750 {} +
  find "${target}/src" -type f -exec chmod 0640 {} +

  if [[ -f "${REPO_ROOT}/app/php/composer.json" ]]; then
    if [[ ! -f "${REPO_ROOT}/app/php/vendor/autoload.php" ]]; then
      composer install --no-dev --prefer-dist --no-interaction --working-dir="${REPO_ROOT}/app/php"
    fi
    rm -rf "${target}/vendor"
    cp -a "${REPO_ROOT}/app/php/vendor" "${target}/vendor"
    install -o www-data -g www-data -m 0640 "${REPO_ROOT}/app/php/composer.json" "${target}/composer.json"
    install -o www-data -g www-data -m 0640 "${REPO_ROOT}/app/php/composer.lock" "${target}/composer.lock"
    chown -R www-data:www-data "${target}/vendor"
    find "${target}/vendor" -type d -exec chmod 0750 {} +
    find "${target}/vendor" -type f -exec chmod 0640 {} +
  fi
}

detect_public_ip() {
  if [[ -n "${PUBLIC_IP}" ]]; then
    printf '%s\n' "${PUBLIC_IP}"
    return 0
  fi
  curl -4fsS --max-time 5 https://api.ipify.org 2>/dev/null || true
}

configure_opendkim() {
  section "configure opendkim"

  local key_dir="${CONFIG_DIR}/opendkim/keys/${MAIL_DOMAIN}"
  local key_private="${key_dir}/${DKIM_SELECTOR}.private"
  local key_txt="${key_dir}/${DKIM_SELECTOR}.txt"
  local key_name="${DKIM_SELECTOR}._domainkey.${MAIL_DOMAIN}"
  local host_fqdn
  host_fqdn="$(hostname -f 2>/dev/null || hostname)"

  install -d -m 0755 -o root -g root "${CONFIG_DIR}/opendkim"
  install -d -m 0750 -o opendkim -g opendkim "${CONFIG_DIR}/opendkim/keys" "${key_dir}"

  if [[ ! -s "${key_private}" ]]; then
    info "generating DKIM key: ${key_private}"
    opendkim-genkey -b 2048 -s "${DKIM_SELECTOR}" -d "${MAIL_DOMAIN}" -D "${key_dir}"
  else
    info "DKIM private key already exists: ${key_private}"
  fi

  chown opendkim:opendkim "${key_dir}" "${key_private}" 2>/dev/null || true
  chmod 0750 "${key_dir}"
  chmod 0600 "${key_private}"
  [[ ! -e "${key_txt}" ]] || chmod 0644 "${key_txt}"

  write_file_if_changed /etc/opendkim.conf 0644 root:root <<EOF
# Managed by yamails install-origin.sh.
Syslog                  yes
SyslogSuccess           yes
LogWhy                  yes
UMask                   007
Canonicalization        relaxed/simple
Mode                    sv
SubDomains              no
AutoRestart             yes
AutoRestartRate         10/1M
Background              yes
DNSTimeout              5
SignatureAlgorithm      rsa-sha256
OversignHeaders         From
UserID                  opendkim:opendkim
Socket                  inet:8891@127.0.0.1
PidFile                 /run/opendkim/opendkim.pid
KeyTable                refile:${CONFIG_DIR}/opendkim/KeyTable
SigningTable            refile:${CONFIG_DIR}/opendkim/SigningTable
ExternalIgnoreList      refile:${CONFIG_DIR}/opendkim/TrustedHosts
InternalHosts           refile:${CONFIG_DIR}/opendkim/TrustedHosts
EOF

  write_file_if_changed /etc/default/opendkim 0644 root:root <<'EOF'
# Managed by yamails install-origin.sh.
RUNDIR=/run/opendkim
USER=opendkim
GROUP=opendkim
PIDFILE=$RUNDIR/opendkim.pid
SOCKET=inet:8891@127.0.0.1
EOF

  write_file_if_changed "${CONFIG_DIR}/opendkim/KeyTable" 0644 root:root <<EOF
${key_name} ${MAIL_DOMAIN}:${DKIM_SELECTOR}:${key_private}
EOF

  write_file_if_changed "${CONFIG_DIR}/opendkim/SigningTable" 0644 root:root <<EOF
*@${MAIL_DOMAIN} ${key_name}
EOF

  write_file_if_changed "${CONFIG_DIR}/opendkim/TrustedHosts" 0644 root:root <<EOF
127.0.0.1
::1
localhost
${MAIL_HOSTNAME}
${host_fqdn}
EOF

  systemctl enable --now rsyslog >/dev/null 2>&1 || true
  systemctl enable --now opendkim
  systemctl restart opendkim
}

configure_postfix() {
  section "configure postfix"

  write_file_if_changed /etc/mailname 0644 root:root <<EOF
${MAIL_DOMAIN}
EOF

  postconf -e "myhostname = ${MAIL_HOSTNAME}"
  postconf -e "mydomain = ${MAIL_DOMAIN}"
  postconf -e "myorigin = /etc/mailname"
  postconf -e "mydestination = localhost"
  postconf -e "relayhost ="
  postconf -e "inet_interfaces = loopback-only"
  postconf -e "inet_protocols = all"
  postconf -e "mynetworks = 127.0.0.0/8 [::1]/128"
  postconf -e "smtp_helo_name = \$myhostname"
  postconf -e "smtp_tls_security_level = may"
  postconf -e "smtp_tls_loglevel = 1"
  postconf -e "smtpd_relay_restrictions = permit_mynetworks,reject_unauth_destination"
  postconf -e "milter_protocol = 6"
  postconf -e "milter_default_action = accept"
  postconf -e "smtpd_milters = inet:127.0.0.1:8891"
  postconf -e "non_smtpd_milters = inet:127.0.0.1:8891"

  postfix check
  systemctl enable --now postfix
  systemctl reload postfix || systemctl restart postfix
}

extract_dkim_value() {
  local txt_file="$1"
  awk '
    BEGIN { in_record = 0 }
    /^[[:space:]]*;/ { next }
    /^[^[:space:]]+[[:space:]]+IN[[:space:]]+TXT/ { in_record = 1 }
    in_record {
      line = $0
      while (match(line, /"[^"]*"/)) {
        printf "%s", substr(line, RSTART + 1, RLENGTH - 2)
        line = substr(line, RSTART + RLENGTH)
      }
      if (line ~ /\)/) {
        printf "\n"
        exit
      }
    }
  ' "${txt_file}"
}

print_dns_next_steps() {
  section "dns records"

  local detected_ip
  detected_ip="$(detect_public_ip)"
  local key_txt="${CONFIG_DIR}/opendkim/keys/${MAIL_DOMAIN}/${DKIM_SELECTOR}.txt"
  local dkim_value=""
  if [[ -s "${key_txt}" ]]; then
    dkim_value="$(extract_dkim_value "${key_txt}")"
  fi

  cat <<EOF
Add or verify these DNS records before expecting reliable outbound delivery:

1. A record
   Name: ${MAIL_HOSTNAME}
   Value: ${detected_ip:-your-server-ip}
   Proxy: DNS only

2. PTR / reverse DNS at your server provider
   ${detected_ip:-your-server-ip} -> ${MAIL_HOSTNAME}

3. SPF
   Type: TXT
   Name: ${MAIL_DOMAIN}
   Value: v=spf1 ip4:${detected_ip:-your-server-ip} -all
   If the domain already has SPF, merge the ip4 mechanism into the existing record.

4. DKIM
   Type: TXT
   Name: ${DKIM_SELECTOR}._domainkey.${MAIL_DOMAIN}
EOF
  if [[ -n "${dkim_value}" ]]; then
    printf '   Value: %s\n' "${dkim_value}"
  else
    printf '   Value: check %s on the server\n' "${key_txt}"
  fi
  cat <<EOF

5. DMARC
   Type: TXT
   Name: _dmarc.${MAIL_DOMAIN}
   Value: v=DMARC1; p=none; adkim=s; aspf=s

Validation commands:
  systemctl status postfix opendkim --no-pager
  postfix check
  opendkim-testkey -d ${MAIL_DOMAIN} -s ${DKIM_SELECTOR} -vvv
  printf 'Subject: yamails outbound test\n\nhello\n' | sendmail -v you@example.com
  tail -f /var/log/mail.log
EOF
}

require_root

section "install packages"
export DEBIAN_FRONTEND=noninteractive
printf 'postfix postfix/mailname string %s\n' "${MAIL_HOSTNAME}" | debconf-set-selections
printf 'postfix postfix/main_mailer_type select Internet Site\n' | debconf-set-selections
apt-get update
apt-get install -y nginx mysql-server php-fpm php-cli php-mysql php-mbstring php-mailparse composer openssl curl ca-certificates dnsutils rsyslog postfix opendkim opendkim-tools mailutils
systemctl enable --now nginx
systemctl enable --now mysql 2>/dev/null || systemctl enable --now mysqld 2>/dev/null || true
systemctl enable --now php8.3-fpm 2>/dev/null || systemctl enable --now php-fpm
systemctl restart php8.3-fpm 2>/dev/null || systemctl restart php-fpm

PHP_SOCK="$(php_fpm_sock)"
if [[ -z "${PHP_SOCK}" ]]; then
  printf 'Could not find php-fpm socket under /run/php\n' >&2
  exit 1
fi
printf 'Using PHP-FPM socket: %s\n' "${PHP_SOCK}"

section "deploy app"
install_php_app "${WEB_ROOT}/mail-webhook"

section "write secrets"
install -d -o root -g www-data -m 0755 "${CONFIG_DIR}"
secret_file="${CONFIG_DIR}/mail-webhook.secret"
admin_psk_file="${CONFIG_DIR}/mail-admin.psk"
db_env_file="${CONFIG_DIR}/mail-db.env"
printf '%s' "${WEBHOOK_SECRET}" | install -o root -g www-data -m 0640 /dev/stdin "${secret_file}"
printf '%s' "${MAIL_ADMIN_PSK}" | install -o root -g www-data -m 0640 /dev/stdin "${admin_psk_file}"

section "configure mysql"
if [[ ! -s "${db_env_file}" ]]; then
  db_password="$(openssl rand -hex 24)"
  cat > /tmp/yamails-mail-db.env <<EOF
EMAIL_DB_DSN="mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=${DB_NAME};charset=utf8mb4"
EMAIL_DB_USER="${DB_USER}"
EMAIL_DB_PASSWORD="${db_password}"
EMAIL_ATTACHMENT_DIR="${DATA_DIR}/attachments"
MAIL_DOMAIN="${MAIL_DOMAIN}"
EOF
  install -o root -g www-data -m 0640 /tmp/yamails-mail-db.env "${db_env_file}"
  rm -f /tmp/yamails-mail-db.env
fi

# shellcheck disable=SC1090
source "${db_env_file}"
install -d -o www-data -g www-data -m 0750 "${EMAIL_ATTACHMENT_DIR:-${DATA_DIR}/attachments}"

escaped_db_password="${EMAIL_DB_PASSWORD//\\/\\\\}"
escaped_db_password="${escaped_db_password//\'/\'\'}"
mysql --protocol=socket -uroot <<SQL
CREATE DATABASE IF NOT EXISTS \`email\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${escaped_db_password}';
ALTER USER '${DB_USER}'@'localhost' IDENTIFIED BY '${escaped_db_password}';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`email\`.* TO '${DB_USER}'@'localhost';
FLUSH PRIVILEGES;
SQL
mysql --protocol=socket -uroot < "${REPO_ROOT}/sql/email_schema.sql"

mysql_column_exists() {
  local table="$1"
  local column="$2"
  mysql --protocol=socket -uroot --batch --skip-column-names -e \
    "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA='email' AND TABLE_NAME='${table}' AND COLUMN_NAME='${column}'"
}

mysql_index_exists() {
  local table="$1"
  local index="$2"
  mysql --protocol=socket -uroot --batch --skip-column-names -e \
    "SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA='email' AND TABLE_NAME='${table}' AND INDEX_NAME='${index}'"
}

ensure_column() {
  local table="$1"
  local column="$2"
  local definition="$3"
  if [[ "$(mysql_column_exists "${table}" "${column}")" == "0" ]]; then
    mysql --protocol=socket -uroot email -e "ALTER TABLE \`${table}\` ${definition}"
  fi
}

ensure_index() {
  local table="$1"
  local index="$2"
  local definition="$3"
  if [[ "$(mysql_index_exists "${table}" "${index}")" == "0" ]]; then
    mysql --protocol=socket -uroot email -e "${definition}"
  fi
}

ensure_column inbounds mail_direction 'ADD COLUMN `mail_direction` VARCHAR(16) NOT NULL DEFAULT '\''inbound'\'' AFTER `id`'
ensure_column inbounds mail_box 'ADD COLUMN `mail_box` VARCHAR(16) NOT NULL DEFAULT '\''inbox'\'' AFTER `mail_direction`'
ensure_column inbounds mail_status 'ADD COLUMN `mail_status` VARCHAR(32) NOT NULL DEFAULT '\''received'\'' AFTER `mail_box`'
ensure_column inbounds sent_at 'ADD COLUMN `sent_at` DATETIME(6) NULL AFTER `received_at`'
ensure_column inbounds updated_at 'ADD COLUMN `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`'
ensure_index inbounds idx_inbounds_box_created 'CREATE INDEX `idx_inbounds_box_created` ON `inbounds` (`mail_box`, `created_at`)'
ensure_index inbounds idx_inbounds_direction_status 'CREATE INDEX `idx_inbounds_direction_status` ON `inbounds` (`mail_direction`, `mail_status`)'

configure_opendkim
configure_postfix

section "origin certificate"
origin_cert="${CONFIG_DIR}/origin.crt"
origin_key="${CONFIG_DIR}/origin.key"
if [[ ! -s "${origin_cert}" || ! -s "${origin_key}" ]]; then
  openssl req -x509 -nodes -newkey rsa:2048 -days 825 \
    -subj "/CN=${ROOT_DOMAIN}" \
    -addext "subjectAltName=DNS:${ROOT_DOMAIN},DNS:${WWW_DOMAIN}" \
    -keyout "${origin_key}" \
    -out "${origin_cert}" >/dev/null 2>&1
  chmod 0600 "${origin_key}"
  chmod 0644 "${origin_cert}"
fi

section "write nginx site"
site="/etc/nginx/sites-available/20-yamails-origin.conf"
cat > "${site}" <<EOF
server {
  listen 80;
  listen [::]:80;
  server_name ${ROOT_DOMAIN} ${WWW_DOMAIN};

  location ^~ /.well-known/acme-challenge/ {
    root /var/www/letsencrypt;
    default_type "text/plain";
  }

  location = ${WEBHOOK_PATH} {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME ${WEB_ROOT}/mail-webhook/receiver.php;
    fastcgi_param SCRIPT_NAME ${WEBHOOK_PATH};
    fastcgi_param WEBHOOK_PATH ${WEBHOOK_PATH};
    fastcgi_param EMAIL_WEBHOOK_SECRET_FILE ${secret_file};
    fastcgi_param EMAIL_ADMIN_PSK_FILE ${admin_psk_file};
    fastcgi_param EMAIL_DB_ENV_FILE ${db_env_file};
    fastcgi_param MAIL_DOMAIN ${MAIL_DOMAIN};
    fastcgi_pass unix:${PHP_SOCK};
    fastcgi_read_timeout 30s;
    client_max_body_size 32m;
  }

  location ^~ /email/admin/mailboxes {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME ${WEB_ROOT}/mail-webhook/receiver.php;
    fastcgi_param SCRIPT_NAME /email/admin/mailboxes;
    fastcgi_param WEBHOOK_PATH ${WEBHOOK_PATH};
    fastcgi_param EMAIL_WEBHOOK_SECRET_FILE ${secret_file};
    fastcgi_param EMAIL_ADMIN_PSK_FILE ${admin_psk_file};
    fastcgi_param EMAIL_DB_ENV_FILE ${db_env_file};
    fastcgi_param MAIL_DOMAIN ${MAIL_DOMAIN};
    fastcgi_pass unix:${PHP_SOCK};
    fastcgi_read_timeout 30s;
    client_max_body_size 256k;
  }

  location / {
    root ${WEB_ROOT};
    try_files \$uri \$uri/ =404;
  }
}

server {
  listen 443 ssl http2;
  listen [::]:443 ssl http2;
  server_name ${ROOT_DOMAIN} ${WWW_DOMAIN};

  ssl_certificate ${origin_cert};
  ssl_certificate_key ${origin_key};
  ssl_protocols TLSv1.2 TLSv1.3;

  location = ${WEBHOOK_PATH} {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME ${WEB_ROOT}/mail-webhook/receiver.php;
    fastcgi_param SCRIPT_NAME ${WEBHOOK_PATH};
    fastcgi_param WEBHOOK_PATH ${WEBHOOK_PATH};
    fastcgi_param EMAIL_WEBHOOK_SECRET_FILE ${secret_file};
    fastcgi_param EMAIL_ADMIN_PSK_FILE ${admin_psk_file};
    fastcgi_param EMAIL_DB_ENV_FILE ${db_env_file};
    fastcgi_param MAIL_DOMAIN ${MAIL_DOMAIN};
    fastcgi_pass unix:${PHP_SOCK};
    fastcgi_read_timeout 30s;
    client_max_body_size 32m;
  }

  location ^~ /email/admin/mailboxes {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME ${WEB_ROOT}/mail-webhook/receiver.php;
    fastcgi_param SCRIPT_NAME /email/admin/mailboxes;
    fastcgi_param WEBHOOK_PATH ${WEBHOOK_PATH};
    fastcgi_param EMAIL_WEBHOOK_SECRET_FILE ${secret_file};
    fastcgi_param EMAIL_ADMIN_PSK_FILE ${admin_psk_file};
    fastcgi_param EMAIL_DB_ENV_FILE ${db_env_file};
    fastcgi_param MAIL_DOMAIN ${MAIL_DOMAIN};
    fastcgi_pass unix:${PHP_SOCK};
    fastcgi_read_timeout 30s;
    client_max_body_size 256k;
  }

  location / {
    root ${WEB_ROOT};
    try_files \$uri \$uri/ =404;
  }
}
EOF

ln -sfn "${site}" /etc/nginx/sites-enabled/20-yamails-origin.conf
nginx -t
systemctl reload nginx

section "summary"
printf 'Webhook: https://%s%s\n' "${ROOT_DOMAIN}" "${WEBHOOK_PATH}"
printf 'Mailbox API: https://%s/email/admin/mailboxes\n' "${ROOT_DOMAIN}"
printf 'Outbound SMTP: sendmail or SMTP 127.0.0.1:25\n'
printf 'Config dir: %s\n' "${CONFIG_DIR}"
print_dns_next_steps
