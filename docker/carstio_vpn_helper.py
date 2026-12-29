#!/usr/bin/env python3
"""Privileged, fixed-action Unix socket helper for Carstio VPN setup."""

from __future__ import annotations

import base64
import ipaddress
import json
import os
from pathlib import Path
import re
import secrets
import signal
import socket
import stat
import struct
import subprocess
import sys
from typing import Any

MAX_REQUEST = 64 * 1024
MAX_QR = 2 * 1024 * 1024


class HelperError(RuntimeError):
    pass


class ServiceStop(Exception):
    pass


def validate_endpoint(value: str) -> str:
    if not value or len(value) > 253 or any(character.isspace() for character in value):
        raise HelperError("Invalid endpoint.")
    try:
        return str(ipaddress.IPv4Address(value))
    except ipaddress.AddressValueError:
        if re.fullmatch(r"[0-9.]+", value):
            raise HelperError("Endpoint must be an IPv4 address or a valid DNS name.")
    labels = value.split(".")
    if any(not re.fullmatch(r"[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?", label) for label in labels):
        raise HelperError("Endpoint must be an IPv4 address or a valid DNS name.")
    return value


def trusted_root_file(path: Path) -> bool:
    """Require an absolute regular file and root-owned, non-writable parents."""
    if not path.is_absolute():
        return False
    current = path
    try:
        while True:
            info = current.lstat()
            expected_type = stat.S_ISREG(info.st_mode) if current == path else stat.S_ISDIR(info.st_mode)
            if not expected_type or info.st_uid != 0 or info.st_mode & 0o022:
                return False
            if current.parent == current:
                return True
            current = current.parent
    except OSError:
        return False


class VpnHelper:
    def __init__(self) -> None:
        self.script = Path(os.environ.get("CARSTIO_VPN_SCRIPT", "/usr/local/libexec/carstio-vpn/carstio-vpn.sh"))
        self.env_file = Path(os.environ.get("CARSTIO_VPN_ENV_FILE", "/opt/carstio/.env.local"))
        self.state_dir = Path(os.environ.get("CARSTIO_VPN_STATE", "/etc/carstio-vpn"))
        self.qr_dir = Path(os.environ.get("CARSTIO_VPN_QR_DIR", "/run/carstio-vpn"))
        self.allowed_uid = int(os.environ.get("CARSTIO_VPN_UID", "1000"))
        self.allowed_gid = int(os.environ.get("CARSTIO_VPN_GID", "45678"))

    def run_script(self, arguments: list[str], timeout: int = 180) -> None:
        if os.geteuid() == 0 and not trusted_root_file(self.script):
            raise HelperError("Refusing a VPN script that is not root-owned and non-writable.")
        command = [str(self.script), *arguments]
        try:
            process = subprocess.Popen(
                command, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, start_new_session=True
            )
            try:
                _, stderr = process.communicate(timeout=timeout)
            except subprocess.TimeoutExpired as exc:
                try:
                    os.killpg(process.pid, signal.SIGTERM)
                except ProcessLookupError:
                    pass
                try:
                    _, stderr = process.communicate(timeout=15)
                except subprocess.TimeoutExpired:
                    try:
                        os.killpg(process.pid, signal.SIGKILL)
                    except ProcessLookupError:
                        pass
                    _, stderr = process.communicate()
                raise HelperError("The host VPN script timed out; its process group was stopped.") from exc
        except HelperError:
            raise
        except OSError as exc:
            raise HelperError(f"VPN script could not be executed: {exc}") from exc
        if process.returncode != 0:
            print(f"VPN script exited {process.returncode}: {stderr[-2000:]}", file=sys.stderr, flush=True)
            raise HelperError("The host VPN script rejected the request; inspect the host journal.")

    def status(self) -> dict[str, Any]:
        states = {}
        for unit in ("wg-quick@wg-carstio.service", "carstio-vpn.service", "carstio-vpn-firewall.service"):
            try:
                result = subprocess.run(
                    ["systemctl", "is-active", unit], capture_output=True, text=True, timeout=10, check=False
                )
                states[unit] = result.stdout.strip() == "active"
            except (OSError, subprocess.TimeoutExpired):
                states[unit] = False
        try:
            configured = (self.state_dir / "owner").read_text(encoding="utf-8").strip() == "wg-carstio"
        except (OSError, UnicodeError):
            configured = False
        return {
            "ok": True,
            "configured": configured,
            "units": states,
        }

    def setup(self, endpoint: str, rekey: bool = False) -> dict[str, Any]:
        endpoint = validate_endpoint(endpoint)
        self.qr_dir.mkdir(mode=0o700, parents=True, exist_ok=True)
        qr_path = self.qr_dir / f"qr-{secrets.token_hex(16)}.png"
        arguments = [
            "--endpoint", endpoint,
            "--qr-file", str(qr_path),
            "--env-local", str(self.env_file),
            "--non-interactive",
        ]
        if rekey:
            arguments.append("--rekey")
        try:
            self.run_script(arguments)
            content = qr_path.read_bytes()
            if len(content) > MAX_QR or not content.startswith(b"\x89PNG\r\n\x1a\n"):
                raise HelperError("The host returned an invalid QR image.")
            return {
                "ok": True,
                "qr_png": base64.b64encode(content).decode("ascii"),
                "message": "Tunnel created. Scan this QR code once with the WireGuard app.",
            }
        finally:
            qr_path.unlink(missing_ok=True)

    def remove(self) -> dict[str, Any]:
        self.run_script(["--retirer", "--env-local", str(self.env_file), "--non-interactive"])
        return {"ok": True, "message": "Tunnel removed. Router port forwarding is not changed."}

    def dispatch(self, request: dict[str, Any]) -> dict[str, Any]:
        action = request.get("action")
        if action == "status":
            return self.status()
        if action == "setup":
            endpoint = request.get("endpoint")
            if not isinstance(endpoint, str):
                raise HelperError("An endpoint is required.")
            rekey = request.get("rekey", False)
            if not isinstance(rekey, bool):
                raise HelperError("Rekey must be a boolean.")
            return self.setup(endpoint, rekey)
        if action == "remove":
            return self.remove()
        raise HelperError("Unknown action.")


def peer_allowed(connection: socket.socket, uid: int) -> bool:
    credentials = connection.getsockopt(socket.SOL_SOCKET, getattr(socket, "SO_PEERCRED", 17), struct.calcsize("3i"))
    _, peer_uid, _ = struct.unpack("3i", credentials)
    # Socket permissions authorize the dedicated group, including supplementary
    # groups; SO_PEERCRED then pins the request to one exact application UID.
    return peer_uid == uid


def receive_request(connection: socket.socket) -> dict[str, Any]:
    data = bytearray()
    while not data.endswith(b"\n"):
        chunk = connection.recv(4096)
        if not chunk:
            break
        data.extend(chunk)
        if len(data) > MAX_REQUEST:
            raise HelperError("Request is too large.")
    request = json.loads(data.decode("utf-8"))
    if not isinstance(request, dict):
        raise HelperError("A JSON object is required.")
    return request


def send_response(connection: socket.socket, response: dict[str, Any]) -> None:
    connection.sendall(json.dumps(response, separators=(",", ":")).encode("utf-8") + b"\n")


def serve(socket_path: Path, helper: VpnHelper) -> None:
    if socket_path.exists():
        if not stat.S_ISSOCK(socket_path.lstat().st_mode):
            raise HelperError(f"Refusing to replace non-socket {socket_path}.")
        probe = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        try:
            probe.settimeout(0.5)
            probe.connect(str(socket_path))
        except (ConnectionRefusedError, FileNotFoundError, socket.timeout):
            socket_path.unlink()
        else:
            raise HelperError(f"Socket {socket_path} is already active.")
        finally:
            probe.close()

    socket_path.parent.mkdir(mode=0o755, parents=True, exist_ok=True)
    server = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
    try:
        server.bind(str(socket_path))
        os.chown(socket_path, 0, helper.allowed_gid)
        os.chmod(socket_path, 0o660)
        server.listen(4)
        server.settimeout(1)
        print(f"Listening on {socket_path}", flush=True)
        while True:
            try:
                connection, _ = server.accept()
            except socket.timeout:
                continue
            with connection:
                connection.settimeout(240)
                try:
                    if not peer_allowed(connection, helper.allowed_uid):
                        raise HelperError("Peer credentials are not allowed.")
                    response = helper.dispatch(receive_request(connection))
                except (HelperError, OSError, UnicodeError, json.JSONDecodeError) as exc:
                    response = {"ok": False, "error": str(exc)}
                try:
                    send_response(connection, response)
                except OSError:
                    # A disconnected client must not terminate the privileged daemon.
                    continue
    finally:
        server.close()
        if socket_path.is_socket():
            socket_path.unlink()


def stop_service(_signum: int, _frame: Any) -> None:
    raise ServiceStop()


def main() -> int:
    if len(sys.argv) == 3 and sys.argv[1] == "validate-endpoint":
        try:
            print(validate_endpoint(sys.argv[2]))
            return 0
        except HelperError as exc:
            print(str(exc), file=sys.stderr)
            return 2
    if len(sys.argv) != 1:
        print(f"Usage: {sys.argv[0]} [validate-endpoint HOST]", file=sys.stderr)
        return 2
    if os.geteuid() == 0 and not trusted_root_file(Path(__file__)):
        print("carstio_vpn_helper: refusing a daemon that is not root-owned and non-writable.", file=sys.stderr)
        return 1
    socket_path = Path(os.environ.get("CARSTIO_VPN_SOCKET", "/run/carstio-vpn-helper.sock"))
    signal.signal(signal.SIGTERM, stop_service)
    signal.signal(signal.SIGINT, stop_service)
    try:
        serve(socket_path, VpnHelper())
    except ServiceStop:
        return 0
    except (HelperError, OSError) as exc:
        print(f"carstio_vpn_helper: {exc}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
