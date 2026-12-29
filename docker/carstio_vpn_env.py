#!/usr/bin/env python3
"""Add or remove one host alternative in TRUSTED_HOSTS, atomically."""

from __future__ import annotations

import argparse
import ipaddress
import os
from pathlib import Path
import re
import stat
import tempfile


class EnvFileError(RuntimeError):
    pass


def escaped_host(host: str) -> str:
    try:
        return re.escape(str(ipaddress.ip_address(host)))
    except ValueError as exc:
        raise EnvFileError(f"Invalid IP address: {host!r}") from exc


def parse_line(line: str) -> tuple[str, str, str, list[str]]:
    body = line.rstrip("\r\n")
    ending = line[len(body) :]
    raw = body.removeprefix("TRUSTED_HOSTS=")
    quote = raw[0] if len(raw) >= 2 and raw[0] == raw[-1] and raw[0] in "'\"" else ""
    inner = raw[1:-1] if quote else raw
    if not inner:
        return quote, ending, inner, []
    if not inner.startswith("^(") or not inner.endswith(")$"):
        raise EnvFileError(
            "Unrecognized TRUSTED_HOSTS format; expected '^(host1|host2)$' "
            "with optional matching quotes."
        )
    alternatives = inner[2:-2].split("|") if inner[2:-2] else []
    return quote, ending, inner, alternatives


def render_line(quote: str, ending: str, alternatives: list[str]) -> str:
    if not alternatives:
        return "TRUSTED_HOSTS=" + ending
    inner = "^(" + "|".join(alternatives) + ")$"
    try:
        re.compile(inner)
    except re.error as exc:
        raise EnvFileError(f"Resulting TRUSTED_HOSTS regex is invalid: {exc}") from exc
    return "TRUSTED_HOSTS=" + quote + inner + quote + ending


def atomic_write(path: Path, lines: list[str], info: os.stat_result | None = None) -> None:
    if info is None:
        info = path.stat()
    descriptor, temporary_name = tempfile.mkstemp(prefix=path.name + ".carstio-", dir=path.parent)
    temporary = Path(temporary_name)
    try:
        with os.fdopen(descriptor, "w", encoding="utf-8", newline="") as handle:
            handle.writelines(lines)
            handle.flush()
            os.fchmod(handle.fileno(), stat.S_IMODE(info.st_mode))
            os.fchown(handle.fileno(), info.st_uid, info.st_gid)
            os.fsync(handle.fileno())
        os.replace(temporary, path)
        directory = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
        try:
            os.fsync(directory)
        finally:
            os.close(directory)
    except Exception:
        temporary.unlink(missing_ok=True)
        raise


def update(path: Path, host: str, remove: bool) -> str:
    escaped = escaped_host(host)
    lines = path.read_text(encoding="utf-8").splitlines(keepends=True)
    indexes = [index for index, line in enumerate(lines) if line.startswith("TRUSTED_HOSTS=")]
    if len(indexes) != 1:
        raise EnvFileError(f"Expected exactly one TRUSTED_HOSTS line in {path}, found {len(indexes)}.")

    index = indexes[0]
    quote, ending, _, alternatives = parse_line(lines[index])
    present = escaped in alternatives
    if remove:
        if not present:
            return "absent"
        alternatives.remove(escaped)
        status = "removed"
    else:
        if present:
            return "present"
        alternatives.append(escaped)
        status = "added"

    candidate = render_line(quote, ending, alternatives)
    if alternatives and not remove:
        pattern = render_line(quote, "", alternatives).removeprefix("TRUSTED_HOSTS=").strip("'\"")
        if not re.fullmatch(pattern, host):
            raise EnvFileError("Resulting TRUSTED_HOSTS regex does not match the VPN host.")
    lines[index] = candidate
    atomic_write(path, lines)
    return status


def restore(path: Path, backup: Path) -> str:
    if backup.is_symlink() or not backup.is_file():
        raise EnvFileError(f"Invalid environment backup: {backup}")
    lines = backup.read_text(encoding="utf-8").splitlines(keepends=True)
    atomic_write(path, lines, backup.stat())
    return "restored"


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=("add", "remove", "restore"))
    parser.add_argument("--file", required=True, type=Path)
    parser.add_argument("--host")
    parser.add_argument("--backup", type=Path)
    args = parser.parse_args()
    if args.action in ("add", "remove") and not args.host:
        parser.error("--host is required for add and remove.")
    if args.action == "restore" and args.backup is None:
        parser.error("--backup is required for restore.")
    try:
        if args.action == "restore":
            status = restore(args.file, args.backup)
        else:
            status = update(args.file, args.host, remove=args.action == "remove")
    except (EnvFileError, OSError, UnicodeError) as exc:
        parser.exit(2, f"carstio_vpn_env: {exc}\n")
    print(status)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
