#!/usr/bin/env python3
"""Manage only the nftables rules owned by Carstio's WireGuard setup."""

from __future__ import annotations

import argparse
import os
from pathlib import Path
import re
import subprocess
import tempfile

COMMENTS = {
    "input_udp": "carstio-vpn-udp",
    "input_http": "carstio-vpn-http",
    "input_drop": "carstio-vpn-input",
    "forward_drop": "carstio-vpn-forward",
}


class FirewallError(RuntimeError):
    pass


def run_nft(arguments: list[str], check: bool = True) -> subprocess.CompletedProcess[str]:
    executable = os.environ.get("NFT", "nft")
    try:
        result = subprocess.run(
            [executable, *arguments],
            capture_output=True,
            text=True,
            timeout=30,
            check=False,
        )
    except (OSError, subprocess.TimeoutExpired) as exc:
        raise FirewallError(f"Cannot execute nft: {exc}") from exc
    if check and result.returncode != 0:
        detail = result.stderr.strip() or result.stdout.strip()
        raise FirewallError(f"nft {' '.join(arguments)} failed: {detail}")
    return result


def preflight() -> None:
    for chain in ("input", "forward"):
        run_nft(["list", "chain", "inet", "filter", chain])


def owned_handles(chain: str) -> list[tuple[str, int]]:
    result = run_nft(["-a", "list", "chain", "inet", "filter", chain])
    handles: list[tuple[str, int]] = []
    for line in result.stdout.splitlines():
        match = re.search(r"#\s*handle\s+(\d+)\s*$", line)
        if match is None:
            continue
        for comment in COMMENTS.values():
            if f'comment "{comment}"' in line:
                handles.append((comment, int(match.group(1))))
    return handles


def insert_lines(interface: str, port: int, vpn_port: int) -> list[str]:
    # Inserts go at the chain head, so listing the drop first leaves both
    # accepts before it and before any broader pre-existing accept rules.
    return [
        f'insert rule inet filter input iifname "{interface}" drop comment "{COMMENTS["input_drop"]}"',
        f'insert rule inet filter input iifname != "{interface}" udp dport {port} accept comment "{COMMENTS["input_udp"]}"',
        f'insert rule inet filter input iifname "{interface}" tcp dport {vpn_port} accept comment "{COMMENTS["input_http"]}"',
        f'insert rule inet filter forward iifname "{interface}" drop comment "{COMMENTS["forward_drop"]}"',
    ]


def delete_lines() -> list[str]:
    lines = []
    for chain in ("input", "forward"):
        for _, handle in owned_handles(chain):
            lines.append(f"delete rule inet filter {chain} handle {handle}")
    return lines


def temporary_transaction(state_dir: Path, lines: list[str]) -> Path:
    descriptor, name = tempfile.mkstemp(prefix=".firewall-", suffix=".nft", dir=state_dir)
    path = Path(name)
    try:
        with os.fdopen(descriptor, "w", encoding="utf-8") as handle:
            handle.write("\n".join(lines) + "\n")
            handle.flush()
            os.fchmod(handle.fileno(), 0o600)
            os.fsync(handle.fileno())
    except Exception:
        path.unlink(missing_ok=True)
        raise
    return path


def check_and_apply(path: Path) -> None:
    try:
        run_nft(["-c", "-f", str(path)])
        run_nft(["-f", str(path)])
    finally:
        path.unlink(missing_ok=True)


def apply(state_dir: Path, interface: str, port: int, vpn_port: int) -> None:
    preflight()
    state_dir.mkdir(mode=0o700, parents=True, exist_ok=True)
    persistent = temporary_transaction(state_dir, insert_lines(interface, port, vpn_port))
    candidate = state_dir / "firewall.nft"
    try:
        run_nft(["-c", "-f", str(persistent)])
        os.replace(persistent, candidate)
    except Exception:
        persistent.unlink(missing_ok=True)
        raise

    transaction = temporary_transaction(state_dir, delete_lines() + candidate.read_text(encoding="utf-8").splitlines())
    check_and_apply(transaction)


def remove(state_dir: Path) -> None:
    preflight()
    lines = delete_lines()
    if lines:
        transaction = temporary_transaction(state_dir, lines)
        check_and_apply(transaction)
    (state_dir / "firewall.nft").unlink(missing_ok=True)


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=("apply", "remove"))
    parser.add_argument("--state-dir", type=Path, default=Path("/etc/carstio-vpn"))
    parser.add_argument("--interface", default="wg-carstio")
    parser.add_argument("--port", type=int, default=51820)
    parser.add_argument("--vpn-port", type=int, default=8767)
    args = parser.parse_args()
    if not (1 <= args.port <= 65535 and 1 <= args.vpn_port <= 65535):
        parser.error("Ports must be between 1 and 65535.")
    if not re.fullmatch(r"[A-Za-z0-9_.-]+", args.interface):
        parser.error("Invalid interface name.")
    try:
        if args.action == "apply":
            apply(args.state_dir, args.interface, args.port, args.vpn_port)
        else:
            remove(args.state_dir)
    except (FirewallError, OSError) as exc:
        parser.exit(2, f"carstio_vpn_firewall: {exc}\n")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
