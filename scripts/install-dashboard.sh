#!/usr/bin/env bash
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

DASHBOARD_DOMAIN="${DASHBOARD_DOMAIN:-mail.example.com}"
DASHBOARD_ALIASES="${DASHBOARD_ALIASES:-}"
APP_ROOT="${APP_ROOT:-/var/www/${DASHBOARD_DOMAIN}}"
WEBHOOK_PATH="${WEBHOOK_PATH:-/email/inbound}"
UI_USER="${UI_USER:-admin}"
UI_PASSWORD="${UI_PASSWORD:-}"
CONFIG_DIR="${CONFIG_DIR:-/etc/yamails}"
DATA_DIR="${DATA_DIR:-/var/lib/yamails}"
EMAIL_SETTINGS_FILE="${EMAIL_SETTINGS_FILE:-${DATA_DIR}/dashboard-settings.env}"
APP_TITLE="${APP_TITLE:-yamails}"
EMAIL_DISPLAY_TIMEZONE="${EMAIL_DISPLAY_TIMEZONE:-UTC}"
MAIL_DOMAIN="${MAIL_DOMAIN:-example.com}"
ASSUME_YES="no"

usage() {
  cat <<USAGE
Usage: UI_PASSWORD=... sudo -E scripts/install-dashboard.sh --yes

Run this script on the dashboard server from a yamails checkout.

Environment:
  DASHBOARD_DOMAIN=${DASHBOARD_DOMAIN}
  DASHBOARD_ALIASES=${DASHBOARD_ALIASES}
  APP_ROOT=${APP_ROOT}
  WEBHOOK_PATH=${WEBHOOK_PATH}
  UI_USER=${UI_USER}
  UI_PASSWORD=${UI_PASSWORD:+[set]}
  CONFIG_DIR=${CONFIG_DIR}
  DATA_DIR=${DATA_DIR}
  EMAIL_SETTINGS_FILE=${EMAIL_SETTINGS_FILE}
  APP_TITLE=${APP_TITLE}
  EMAIL_DISPLAY_TIMEZONE=${EMAIL_DISPLAY_TIMEZONE}
  MAIL_DOMAIN=${MAIL_DOMAIN}

The dashboard reuses ${CONFIG_DIR}/mail-webhook.secret,
${CONFIG_DIR}/mail-admin.psk, and ${CONFIG_DIR}/mail-db.env created by
install-origin.sh.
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

if [[ -z "${UI_PASSWORD}" && -f "${REPO_ROOT}/.env.email-dashboard" ]]; then
  # shellcheck disable=SC1091
  source "${REPO_ROOT}/.env.email-dashboard"
  UI_USER="${UI_USER:-admin}"
  UI_PASSWORD="${UI_PASSWORD:-}"
fi

if [[ -f "${CONFIG_DIR}/mail-db.env" ]]; then
  # shellcheck disable=SC1090
  source "${CONFIG_DIR}/mail-db.env"
  MAIL_DOMAIN="${MAIL_DOMAIN:-example.com}"
fi

if [[ -z "${UI_PASSWORD}" ]]; then
  printf 'UI_PASSWORD is required. Put it in .env.email-dashboard or pass it as an environment variable.\n' >&2
  exit 2
fi

if [[ "${ASSUME_YES}" != "yes" ]]; then
  cat >&2 <<NOTICE
Refusing to install without --yes.

Domain:       ${DASHBOARD_DOMAIN}
Aliases:      ${DASHBOARD_ALIASES:-none}
App root:     ${APP_ROOT}
UI user:      ${UI_USER}
UI password:  ${UI_PASSWORD:+[set]}
Config dir:   ${CONFIG_DIR}
Settings:     ${EMAIL_SETTINGS_FILE}
App title:    ${APP_TITLE}
Timezone:     ${EMAIL_DISPLAY_TIMEZONE}

Run again with --yes after reviewing this script.
NOTICE
  exit 2
fi

section() {
  printf '\n===== %s =====\n' "$1"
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
  install -o www-data -g www-data -m 0640 "${REPO_ROOT}/app/php/receiver.php" "${target}/app.php"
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

require_root

section "install packages"
export DEBIAN_FRONTEND=noninteractive
apt-get update
apt-get install -y nginx php-fpm php-cli php-mysql php-mbstring php-mailparse composer openssl curl apache2-utils
systemctl enable --now nginx
systemctl enable --now php8.3-fpm 2>/dev/null || systemctl enable --now php-fpm
systemctl restart php8.3-fpm 2>/dev/null || systemctl restart php-fpm

for path in "${CONFIG_DIR}/mail-webhook.secret" "${CONFIG_DIR}/mail-admin.psk" "${CONFIG_DIR}/mail-db.env"; do
  if [[ ! -s "${path}" ]]; then
    printf 'Missing required config: %s\n' "${path}" >&2
    printf 'Run install-origin.sh first, or copy the config files to this server.\n' >&2
    exit 1
  fi
done

PHP_SOCK="$(php_fpm_sock)"
if [[ -z "${PHP_SOCK}" ]]; then
  printf 'Could not find php-fpm socket under /run/php\n' >&2
  exit 1
fi
printf 'Using PHP-FPM socket: %s\n' "${PHP_SOCK}"

section "deploy app"
install_php_app "${APP_ROOT}"

section "dashboard settings"
settings_dir="$(dirname "${EMAIL_SETTINGS_FILE}")"
install -d -o www-data -g www-data -m 0750 "${settings_dir}"
if [[ ! -s "${EMAIL_SETTINGS_FILE}" ]]; then
  tmp_settings="$(mktemp)"
  {
    printf 'EMAIL_DISPLAY_TIMEZONE=%s\n' "${EMAIL_DISPLAY_TIMEZONE}"
    printf 'APP_TITLE=%s\n' "${APP_TITLE}"
  } > "${tmp_settings}"
  install -o www-data -g www-data -m 0640 "${tmp_settings}" "${EMAIL_SETTINGS_FILE}"
  rm -f "${tmp_settings}"
else
  chown www-data:www-data "${EMAIL_SETTINGS_FILE}"
  chmod 0640 "${EMAIL_SETTINGS_FILE}"
fi

section "basic auth"
htpasswd_file="/etc/nginx/htpasswd-yamails-dashboard"
printf '%s:' "${UI_USER}" > /tmp/yamails-dashboard.htpasswd
printf '%s' "${UI_PASSWORD}" | openssl passwd -apr1 -stdin >> /tmp/yamails-dashboard.htpasswd
install -o root -g www-data -m 0640 /tmp/yamails-dashboard.htpasswd "${htpasswd_file}"
rm -f /tmp/yamails-dashboard.htpasswd

section "origin certificate"
origin_cert="${CONFIG_DIR}/dashboard-origin.crt"
origin_key="${CONFIG_DIR}/dashboard-origin.key"
server_names="${DASHBOARD_DOMAIN} ${DASHBOARD_ALIASES:-}"
san="DNS:${DASHBOARD_DOMAIN}"
for alias in ${DASHBOARD_ALIASES:-}; do
  san="${san},DNS:${alias}"
done
if [[ ! -s "${origin_cert}" || ! -s "${origin_key}" ]]; then
  openssl req -x509 -nodes -newkey rsa:2048 -days 825 \
    -subj "/CN=${DASHBOARD_DOMAIN}" \
    -addext "subjectAltName=${san}" \
    -keyout "${origin_key}" \
    -out "${origin_cert}" >/dev/null 2>&1
  chmod 0600 "${origin_key}"
  chmod 0644 "${origin_cert}"
fi

section "write nginx site"
site="/etc/nginx/sites-available/30-yamails-dashboard.conf"
cat > "${site}" <<EOF
server {
  listen 80;
  listen [::]:80;
  server_name ${server_names};

  location ^~ /.well-known/acme-challenge/ {
    root /var/www/letsencrypt;
    default_type "text/plain";
    auth_basic off;
  }

  location = ${WEBHOOK_PATH} {
    auth_basic off;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME ${APP_ROOT}/app.php;
    fastcgi_param SCRIPT_NAME ${WEBHOOK_PATH};
    fastcgi_param WEBHOOK_PATH ${WEBHOOK_PATH};
    fastcgi_param EMAIL_WEBHOOK_SECRET_FILE ${CONFIG_DIR}/mail-webhook.secret;
    fastcgi_param EMAIL_ADMIN_PSK_FILE ${CONFIG_DIR}/mail-admin.psk;
    fastcgi_param EMAIL_DB_ENV_FILE ${CONFIG_DIR}/mail-db.env;
    fastcgi_param EMAIL_SETTINGS_FILE ${EMAIL_SETTINGS_FILE};
    fastcgi_param MAIL_DOMAIN ${MAIL_DOMAIN};
    fastcgi_param EMAIL_DISPLAY_TIMEZONE ${EMAIL_DISPLAY_TIMEZONE};
    fastcgi_pass unix:${PHP_SOCK};
    fastcgi_read_timeout 30s;
    client_max_body_size 32m;
  }

  location ^~ /email/admin/mailboxes {
    auth_basic off;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME ${APP_ROOT}/app.php;
    fastcgi_param SCRIPT_NAME /email/admin/mailboxes;
    fastcgi_param WEBHOOK_PATH ${WEBHOOK_PATH};
    fastcgi_param EMAIL_WEBHOOK_SECRET_FILE ${CONFIG_DIR}/mail-webhook.secret;
    fastcgi_param EMAIL_ADMIN_PSK_FILE ${CONFIG_DIR}/mail-admin.psk;
    fastcgi_param EMAIL_DB_ENV_FILE ${CONFIG_DIR}/mail-db.env;
    fastcgi_param EMAIL_SETTINGS_FILE ${EMAIL_SETTINGS_FILE};
    fastcgi_param MAIL_DOMAIN ${MAIL_DOMAIN};
    fastcgi_param EMAIL_DISPLAY_TIMEZONE ${EMAIL_DISPLAY_TIMEZONE};
    fastcgi_pass unix:${PHP_SOCK};
    fastcgi_read_timeout 30s;
    client_max_body_size 256k;
  }

  location ^~ /_protected_attachments/ {
    internal;
    alias ${DATA_DIR}/attachments/;
  }

  location ~ \.php$ {
    return 404;
  }

  location / {
    auth_basic "Email Console";
    auth_basic_user_file ${htpasswd_file};
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME ${APP_ROOT}/app.php;
    fastcgi_param SCRIPT_NAME /index.php;
    fastcgi_param WEBHOOK_PATH ${WEBHOOK_PATH};
    fastcgi_param EMAIL_WEBHOOK_SECRET_FILE ${CONFIG_DIR}/mail-webhook.secret;
    fastcgi_param EMAIL_ADMIN_PSK_FILE ${CONFIG_DIR}/mail-admin.psk;
    fastcgi_param EMAIL_DB_ENV_FILE ${CONFIG_DIR}/mail-db.env;
    fastcgi_param EMAIL_SETTINGS_FILE ${EMAIL_SETTINGS_FILE};
    fastcgi_param MAIL_DOMAIN ${MAIL_DOMAIN};
    fastcgi_param EMAIL_DISPLAY_TIMEZONE ${EMAIL_DISPLAY_TIMEZONE};
    fastcgi_param PHP_VALUE "upload_max_filesize=12M\npost_max_size=16M";
    fastcgi_pass unix:${PHP_SOCK};
    fastcgi_read_timeout 30s;
    client_max_body_size 32m;
  }
}

server {
  listen 443 ssl http2;
  listen [::]:443 ssl http2;
  server_name ${server_names};

  ssl_certificate ${origin_cert};
  ssl_certificate_key ${origin_key};
  ssl_protocols TLSv1.2 TLSv1.3;

  location = ${WEBHOOK_PATH} {
    auth_basic off;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME ${APP_ROOT}/app.php;
    fastcgi_param SCRIPT_NAME ${WEBHOOK_PATH};
    fastcgi_param WEBHOOK_PATH ${WEBHOOK_PATH};
    fastcgi_param EMAIL_WEBHOOK_SECRET_FILE ${CONFIG_DIR}/mail-webhook.secret;
    fastcgi_param EMAIL_ADMIN_PSK_FILE ${CONFIG_DIR}/mail-admin.psk;
    fastcgi_param EMAIL_DB_ENV_FILE ${CONFIG_DIR}/mail-db.env;
    fastcgi_param EMAIL_SETTINGS_FILE ${EMAIL_SETTINGS_FILE};
    fastcgi_param MAIL_DOMAIN ${MAIL_DOMAIN};
    fastcgi_param EMAIL_DISPLAY_TIMEZONE ${EMAIL_DISPLAY_TIMEZONE};
    fastcgi_pass unix:${PHP_SOCK};
    fastcgi_read_timeout 30s;
    client_max_body_size 32m;
  }

  location ^~ /email/admin/mailboxes {
    auth_basic off;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME ${APP_ROOT}/app.php;
    fastcgi_param SCRIPT_NAME /email/admin/mailboxes;
    fastcgi_param WEBHOOK_PATH ${WEBHOOK_PATH};
    fastcgi_param EMAIL_WEBHOOK_SECRET_FILE ${CONFIG_DIR}/mail-webhook.secret;
    fastcgi_param EMAIL_ADMIN_PSK_FILE ${CONFIG_DIR}/mail-admin.psk;
    fastcgi_param EMAIL_DB_ENV_FILE ${CONFIG_DIR}/mail-db.env;
    fastcgi_param EMAIL_SETTINGS_FILE ${EMAIL_SETTINGS_FILE};
    fastcgi_param MAIL_DOMAIN ${MAIL_DOMAIN};
    fastcgi_param EMAIL_DISPLAY_TIMEZONE ${EMAIL_DISPLAY_TIMEZONE};
    fastcgi_pass unix:${PHP_SOCK};
    fastcgi_read_timeout 30s;
    client_max_body_size 256k;
  }

  location ^~ /_protected_attachments/ {
    internal;
    alias ${DATA_DIR}/attachments/;
  }

  location ~ \.php$ {
    return 404;
  }

  location / {
    auth_basic "Email Console";
    auth_basic_user_file ${htpasswd_file};
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME ${APP_ROOT}/app.php;
    fastcgi_param SCRIPT_NAME /index.php;
    fastcgi_param WEBHOOK_PATH ${WEBHOOK_PATH};
    fastcgi_param EMAIL_WEBHOOK_SECRET_FILE ${CONFIG_DIR}/mail-webhook.secret;
    fastcgi_param EMAIL_ADMIN_PSK_FILE ${CONFIG_DIR}/mail-admin.psk;
    fastcgi_param EMAIL_DB_ENV_FILE ${CONFIG_DIR}/mail-db.env;
    fastcgi_param EMAIL_SETTINGS_FILE ${EMAIL_SETTINGS_FILE};
    fastcgi_param MAIL_DOMAIN ${MAIL_DOMAIN};
    fastcgi_param EMAIL_DISPLAY_TIMEZONE ${EMAIL_DISPLAY_TIMEZONE};
    fastcgi_param PHP_VALUE "upload_max_filesize=12M\npost_max_size=16M";
    fastcgi_pass unix:${PHP_SOCK};
    fastcgi_read_timeout 30s;
    client_max_body_size 32m;
  }
}
EOF

ln -sfn "${site}" /etc/nginx/sites-enabled/30-yamails-dashboard.conf
nginx -t
systemctl reload nginx

section "summary"
printf 'Dashboard: https://%s/inbounds\n' "${DASHBOARD_DOMAIN}"
printf 'App root: %s\n' "${APP_ROOT}"
printf 'Nginx site: %s\n' "${site}"
