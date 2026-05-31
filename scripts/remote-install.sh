#!/usr/bin/env bash
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

HOST="${HOST:-}"
SUBCOMMAND="${1:-}"
if [[ $# -gt 0 ]]; then
  shift
fi

usage() {
  cat <<USAGE
Usage:
  HOST=root@203.0.113.10 scripts/remote-install.sh origin --yes
  HOST=root@203.0.113.10 scripts/remote-install.sh dashboard --yes

This script runs on your local machine. It uploads the current yamails checkout
to a temporary directory on the target server, then runs the matching server-side
installer there:

  origin    -> scripts/install-origin.sh
  dashboard -> scripts/install-dashboard.sh

Pass installer environment variables to this script; selected values are
forwarded to the remote installer.
USAGE
}

if [[ -z "${HOST}" || "${SUBCOMMAND}" == "-h" || "${SUBCOMMAND}" == "--help" ]]; then
  usage
  if [[ -z "${HOST}" ]]; then
    exit 2
  fi
  exit 0
fi

case "${SUBCOMMAND}" in
  origin)
    REMOTE_SCRIPT="scripts/install-origin.sh"
    ;;
  dashboard)
    REMOTE_SCRIPT="scripts/install-dashboard.sh"
    ;;
  *)
    printf 'Unknown remote install target: %s\n\n' "${SUBCOMMAND}" >&2
    usage >&2
    exit 2
    ;;
esac

if [[ ! -f "${REPO_ROOT}/${REMOTE_SCRIPT}" ]]; then
  printf 'Missing %s. Run from a complete yamails checkout.\n' "${REMOTE_SCRIPT}" >&2
  exit 2
fi

tmpdir="$(mktemp -d)"
trap 'rm -rf "${tmpdir}"' EXIT

archive="${tmpdir}/yamails.tgz"
COPYFILE_DISABLE=1 tar --no-xattrs \
  --exclude='.git' \
  --exclude='.env*' \
  --exclude='app/php/vendor' \
  --exclude='worker/.wrangler' \
  -C "$(dirname "${REPO_ROOT}")" \
  -czf "${archive}" "$(basename "${REPO_ROOT}")"

remote_dir="/tmp/yamails-install-$(date +%s)-$$"
remote_archive="${remote_dir}/yamails.tgz"

ssh -o BatchMode=yes -o ConnectTimeout=8 "${HOST}" "mkdir -p '${remote_dir}'"
scp -q -o BatchMode=yes -o ConnectTimeout=8 "${archive}" "${HOST}:${remote_archive}"

forward_env() {
  local name
  for name in \
    ROOT_DOMAIN WWW_DOMAIN WEB_ROOT WEBHOOK_PATH MAIL_DOMAIN WEBHOOK_SECRET \
    MAIL_HOSTNAME DKIM_SELECTOR PUBLIC_IP MAIL_ADMIN_PSK CONFIG_DIR DATA_DIR DB_USER DASHBOARD_DOMAIN \
    DASHBOARD_ALIASES APP_ROOT UI_USER UI_PASSWORD EMAIL_SETTINGS_FILE \
    APP_TITLE EMAIL_DISPLAY_TIMEZONE; do
    if [[ -n "${!name-}" ]]; then
      printf '%s=%q ' "${name}" "${!name}"
    fi
  done
}

remote_env="$(forward_env)"
remote_args=("$@")
remote_args_quoted=""
for arg in "${remote_args[@]}"; do
  remote_args_quoted+=" $(printf '%q' "${arg}")"
done

ssh -o BatchMode=yes -o ConnectTimeout=8 "${HOST}" \
  "set -euo pipefail; tar -C '${remote_dir}' -xzf '${remote_archive}'; cd '${remote_dir}/$(basename "${REPO_ROOT}")'; ${remote_env} bash '${REMOTE_SCRIPT}'${remote_args_quoted}"

printf 'Remote installer finished on %s. Temporary checkout: %s/%s\n' "${HOST}" "${remote_dir}" "$(basename "${REPO_ROOT}")"
