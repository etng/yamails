#!/usr/bin/env python3
"""Manage yamails work mailboxes for Cloudflare Email Routing.

The script talks to the PHP admin API using a small PSK header. It can also
call Wrangler to create/delete Cloudflare Email Routing rules that deliver
mail to the deployed Email Worker.
"""

from __future__ import annotations

import argparse
import json
import os
import re
import subprocess
import sys
from pathlib import Path
from typing import Any, Dict, Iterable, List, Optional
from urllib.error import HTTPError, URLError
from urllib.parse import quote
from urllib.request import Request, urlopen


DEFAULT_ADMIN_URL = "https://example.com/email/admin/mailboxes"
DEFAULT_DOMAIN = "example.com"
DEFAULT_WORKER = "yamails-email-to-webhook"


def repo_root() -> Path:
    return Path(__file__).resolve().parents[1]


class MailAdminAPIError(RuntimeError):
    def __init__(self, method: str, url: str, status: int, body: Any):
        self.method = method
        self.url = url
        self.status = status
        self.body = body
        super().__init__(f"{method} {url} failed with HTTP {status}: {body}")


def load_env_file(path: Path, *, overwrite: bool = False) -> None:
    if not path.is_file():
        return
    for line in path.read_text(encoding="utf-8").splitlines():
        raw = line.strip()
        if not raw or raw.startswith("#") or "=" not in raw:
            continue
        key, value = raw.split("=", 1)
        key = key.strip()
        value = value.strip().strip("'\"")
        if overwrite or key not in os.environ:
            os.environ[key] = value


def normalize_mailbox_address(value: str, default_domain: str) -> str:
    raw = value.strip().lower()
    if "@" not in raw:
        raw = f"{raw}@{default_domain.strip().lower()}"
    local_part, _, domain = raw.partition("@")
    if not local_part or not domain or domain != default_domain.strip().lower():
        raise ValueError(f"mailbox must be under {default_domain}: {value}")
    if not re.fullmatch(r"[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}", raw):
        raise ValueError(f"invalid mailbox address: {value}")
    return raw


def build_mailbox_payload(
    *,
    address: str,
    display_name: Optional[str] = None,
    staff_name: Optional[str] = None,
    department: Optional[str] = None,
    note: Optional[str] = None,
    enabled: bool = True,
    cf_rule_id: Optional[str] = None,
    cf_rule_name: Optional[str] = None,
) -> Dict[str, Any]:
    payload: Dict[str, Any] = {
        "address": address,
        "display_name": display_name,
        "staff_name": staff_name,
        "department": department,
        "note": note,
        "enabled": enabled,
    }
    if cf_rule_id is not None:
        payload["cf_rule_id"] = cf_rule_id
    if cf_rule_name is not None:
        payload["cf_rule_name"] = cf_rule_name
    return payload


def build_cf_create_rule_command(*, domain: str, address: str, worker: str) -> List[str]:
    return [
        "npx",
        "wrangler",
        "email",
        "routing",
        "rules",
        "create",
        domain,
        "--name",
        f"{address} to {worker}",
        "--match-type",
        "literal",
        "--match-field",
        "to",
        "--match-value",
        address,
        "--action-type",
        "worker",
        "--action-value",
        worker,
    ]


def build_cf_delete_rule_command(*, domain: str, rule_id: str) -> List[str]:
    return ["npx", "wrangler", "email", "routing", "rules", "delete", domain, rule_id, "--force"]


def parse_cf_rule_id(output: str) -> Optional[str]:
    patterns = [
        r"routing rule:\s*([0-9a-fA-F-]{32,36})",
        r"\bid[:=]\s*([0-9a-fA-F-]{32,36})",
        r"\b([0-9a-fA-F]{32}|[0-9a-fA-F-]{36})\b",
    ]
    for pattern in patterns:
        match = re.search(pattern, output)
        if match:
            return match.group(1)
    return None


class MailAdminClient:
    def __init__(self, admin_url: str, psk: str, timeout: float = 20.0):
        self.admin_url = admin_url.rstrip("/")
        self.psk = psk
        self.timeout = timeout
        self._requests_session = None

    def build_request(self, method: str, address: Optional[str] = None, payload: Optional[Dict[str, Any]] = None) -> Dict[str, Any]:
        url = self.admin_url
        if address:
            url += "/" + quote(address, safe="")
        headers = {
            "Accept": "application/json",
            "User-Agent": "yamails-mailboxes/1.0",
            "X-Yamails-Admin-PSK": self.psk,
        }
        data = None
        if payload is not None:
            headers["Content-Type"] = "application/json"
            data = json.dumps(payload, ensure_ascii=False).encode("utf-8")
        return {"method": method, "url": url, "headers": headers, "data": data}

    def request(self, method: str, address: Optional[str] = None, payload: Optional[Dict[str, Any]] = None) -> Any:
        request = self.build_request(method, address, payload)
        try:
            import requests  # type: ignore

            if self._requests_session is None:
                self._requests_session = requests.Session()
            response = self._requests_session.request(
                request["method"],
                request["url"],
                headers=request["headers"],
                data=request["data"],
                timeout=self.timeout,
            )
            body = parse_response_body(response.text)
            if response.status_code >= 400:
                raise MailAdminAPIError(method, request["url"], response.status_code, body)
            return body
        except ImportError:
            return self._urllib_request(request)

    def _urllib_request(self, request: Dict[str, Any]) -> Any:
        req = Request(request["url"], data=request["data"], headers=request["headers"], method=request["method"])
        try:
            with urlopen(req, timeout=self.timeout) as response:
                raw = response.read().decode("utf-8", errors="replace")
                return parse_response_body(raw)
        except HTTPError as exc:
            raw = exc.read().decode("utf-8", errors="replace")
            raise MailAdminAPIError(request["method"], request["url"], exc.code, parse_response_body(raw)) from exc
        except URLError as exc:
            raise RuntimeError(f"{request['method']} {request['url']} failed: {exc}") from exc

    def list_mailboxes(self) -> List[Dict[str, Any]]:
        response = self.request("GET")
        return list(response.get("mailboxes", []))

    def upsert_mailbox(self, payload: Dict[str, Any]) -> Dict[str, Any]:
        response = self.request("POST", payload=payload)
        return dict(response.get("mailbox", {}))

    def update_mailbox(self, address: str, payload: Dict[str, Any]) -> Dict[str, Any]:
        response = self.request("PATCH", address=address, payload=payload)
        return dict(response.get("mailbox", {}))

    def disable_mailbox(self, address: str) -> Dict[str, Any]:
        response = self.request("DELETE", address=address)
        return dict(response.get("mailbox", {}))


def parse_response_body(raw: str) -> Any:
    if raw == "":
        return None
    try:
        return json.loads(raw)
    except json.JSONDecodeError:
        return raw


def positive_float(value: str) -> float:
    number = float(value)
    if number <= 0:
        raise argparse.ArgumentTypeError("timeout must be positive")
    return number


def run_command(command: List[str], *, dry_run: bool) -> str:
    if dry_run:
        return "DRY-RUN " + " ".join(command)
    proc = subprocess.run(command, text=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False)
    output = proc.stdout + proc.stderr
    if proc.returncode != 0:
        raise RuntimeError(output.strip() or f"command failed: {' '.join(command)}")
    return output


def find_mailbox(mailboxes: Iterable[Dict[str, Any]], address: str) -> Optional[Dict[str, Any]]:
    for mailbox in mailboxes:
        if mailbox.get("address") == address:
            return mailbox
    return None


def print_result(data: Dict[str, Any], *, as_json: bool) -> None:
    if as_json:
        print(json.dumps(data, ensure_ascii=False, indent=2, sort_keys=True))
        return

    command = data.get("command")
    if command == "list":
        for mailbox in data.get("mailboxes", []):
            status = "enabled" if int(mailbox.get("enabled", 0)) else "disabled"
            rule = mailbox.get("cf_rule_id") or "-"
            print(f"{mailbox.get('address')}\t{status}\tcf_rule={rule}\t{mailbox.get('display_name') or ''}")
        return

    mailbox = data.get("mailbox", {})
    print(f"Mailbox: {mailbox.get('address')} enabled={mailbox.get('enabled')} cf_rule_id={mailbox.get('cf_rule_id') or '-'}")
    if data.get("cf_output"):
        print(data["cf_output"].strip())


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        description="Manage yamails work mailboxes and Cloudflare Email Routing rules.",
        formatter_class=argparse.ArgumentDefaultsHelpFormatter,
    )
    parser.add_argument("--admin-url", default=os.getenv("MAIL_ADMIN_URL", DEFAULT_ADMIN_URL), help="Mailbox admin API URL")
    parser.add_argument("--psk", help="Admin API PSK. Prefer MAIL_ADMIN_PSK env or .env.mail-admin.")
    parser.add_argument("--domain", default=os.getenv("MAIL_DOMAIN", DEFAULT_DOMAIN), help="Mailbox domain")
    parser.add_argument("--worker", default=os.getenv("CF_WORKER", DEFAULT_WORKER), help="Cloudflare Email Worker name")
    parser.add_argument("--timeout", type=positive_float, default=20.0, help="HTTP timeout seconds")
    parser.add_argument("--json", action="store_true", help="Print JSON output")
    parser.add_argument("--dry-run", action="store_true", help="Print planned API/CF operations without changing anything")

    subparsers = parser.add_subparsers(dest="command", required=True)

    add = subparsers.add_parser("add", help="Create or update a work mailbox and optionally create its CF rule")
    add.add_argument("address", help="Mailbox local part or full address")
    add.add_argument("--display-name", help="Human-readable mailbox name")
    add.add_argument("--staff-name", help="Staff owner name")
    add.add_argument("--department", help="Department/team")
    add.add_argument("--note", help="Free-form note")
    add.add_argument("--cf-rule-id", help="Record an existing Cloudflare Email Routing rule id")
    add.add_argument("--cf-rule-name", help="Record an existing Cloudflare Email Routing rule name")
    add.add_argument("--no-cf", action="store_true", help="Only update MySQL; do not call Wrangler")
    add.add_argument("--force-cf", action="store_true", help="Create a new CF rule even if cf_rule_id is already stored")

    disable = subparsers.add_parser("disable", help="Disable a mailbox and optionally delete its CF rule")
    disable.add_argument("address", help="Mailbox local part or full address")
    disable.add_argument("--no-cf", action="store_true", help="Only disable in MySQL; do not delete CF rule")
    disable.add_argument("--ignore-cf-errors", action="store_true", help="Disable in MySQL even if CF rule deletion fails")

    subparsers.add_parser("list", help="List mailboxes stored in MySQL")
    subparsers.add_parser("sync-cf", help="Create missing CF worker rules for enabled mailboxes")
    return parser


def run_add(args: argparse.Namespace, client: MailAdminClient) -> Dict[str, Any]:
    address = normalize_mailbox_address(args.address, args.domain)
    payload = build_mailbox_payload(
        address=address,
        display_name=args.display_name,
        staff_name=args.staff_name,
        department=args.department,
        note=args.note,
        enabled=True,
        cf_rule_id=args.cf_rule_id,
        cf_rule_name=args.cf_rule_name,
    )

    if args.dry_run:
        mailbox = payload
    else:
        mailbox = client.upsert_mailbox(payload)

    cf_output = None
    if not args.no_cf and (args.force_cf or not mailbox.get("cf_rule_id")):
        command = build_cf_create_rule_command(domain=args.domain, address=address, worker=args.worker)
        cf_output = run_command(command, dry_run=args.dry_run)
        rule_id = parse_cf_rule_id(cf_output)
        if rule_id and not args.dry_run:
            mailbox = client.update_mailbox(
                address,
                {"cf_rule_id": rule_id, "cf_rule_name": f"{address} to {args.worker}", "enabled": True},
            )

    return {"command": "add", "mailbox": mailbox, "cf_output": cf_output}


def run_disable(args: argparse.Namespace, client: MailAdminClient) -> Dict[str, Any]:
    address = normalize_mailbox_address(args.address, args.domain)
    mailbox = find_mailbox(client.list_mailboxes(), address) if not args.dry_run else {}
    cf_output = None
    rule_id = mailbox.get("cf_rule_id") if mailbox else None

    if rule_id and not args.no_cf:
        try:
            cf_output = run_command(build_cf_delete_rule_command(domain=args.domain, rule_id=str(rule_id)), dry_run=args.dry_run)
        except RuntimeError:
            if not args.ignore_cf_errors:
                raise
            cf_output = f"ignored CF delete failure for rule {rule_id}"

    disabled = {"address": address, "enabled": False} if args.dry_run else client.disable_mailbox(address)
    if not args.dry_run and disabled.get("cf_rule_id"):
        disabled = client.update_mailbox(address, {"cf_rule_id": None, "cf_rule_name": None, "enabled": False})
    return {"command": "disable", "mailbox": disabled, "cf_output": cf_output}


def run_list(args: argparse.Namespace, client: MailAdminClient) -> Dict[str, Any]:
    mailboxes = [] if args.dry_run else client.list_mailboxes()
    return {"command": "list", "mailboxes": mailboxes}


def run_sync_cf(args: argparse.Namespace, client: MailAdminClient) -> Dict[str, Any]:
    mailboxes = client.list_mailboxes() if not args.dry_run else []
    results = []
    for mailbox in mailboxes:
        if not int(mailbox.get("enabled", 0)) or mailbox.get("cf_rule_id"):
            continue
        address = str(mailbox["address"])
        output = run_command(build_cf_create_rule_command(domain=args.domain, address=address, worker=args.worker), dry_run=args.dry_run)
        rule_id = parse_cf_rule_id(output)
        if rule_id and not args.dry_run:
            mailbox = client.update_mailbox(address, {"cf_rule_id": rule_id, "cf_rule_name": f"{address} to {args.worker}"})
        results.append({"address": address, "cf_rule_id": rule_id, "output": output})
    return {"command": "sync-cf", "results": results}


def main(argv: Optional[List[str]] = None) -> int:
    load_env_file(repo_root() / ".env.mail-admin")
    parser = build_parser()
    args = parser.parse_args(argv)
    psk = args.psk or os.getenv("MAIL_ADMIN_PSK")
    if not psk:
        parser.error("missing admin PSK; set MAIL_ADMIN_PSK, create .env.mail-admin, or pass --psk")

    client = MailAdminClient(args.admin_url, psk, timeout=args.timeout)
    if args.command == "add":
        result = run_add(args, client)
    elif args.command == "disable":
        result = run_disable(args, client)
    elif args.command == "list":
        result = run_list(args, client)
    elif args.command == "sync-cf":
        result = run_sync_cf(args, client)
    else:
        parser.error(f"unsupported command: {args.command}")
        return 2

    print_result(result, as_json=args.json)
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except (MailAdminAPIError, RuntimeError, ValueError) as exc:
        print(str(exc), file=sys.stderr)
        raise SystemExit(1)
