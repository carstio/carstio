import base64
import importlib.util
import json
import os
from pathlib import Path
import socket
import struct
import tempfile
import threading
import time
import unittest
from unittest import mock

MODULE_PATH = Path(__file__).parents[2] / "docker" / "carstio_vpn_helper.py"
SPEC = importlib.util.spec_from_file_location("carstio_vpn_helper", MODULE_PATH)
helper_module = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(helper_module)


class EndpointTest(unittest.TestCase):
    def test_valid_endpoints(self):
        self.assertEqual(helper_module.validate_endpoint("192.0.2.10"), "192.0.2.10")
        self.assertEqual(helper_module.validate_endpoint("vpn.example.com"), "vpn.example.com")

    def test_invalid_endpoints(self):
        for value in ("https://vpn.example.com", "vpn.example.com:51820", "bad host", "-bad.example", "999.1.1.1"):
            with self.subTest(value=value), self.assertRaises(helper_module.HelperError):
                helper_module.validate_endpoint(value)


class TrustedPathTest(unittest.TestCase):
    def test_relative_and_world_writable_paths_are_rejected(self):
        self.assertFalse(helper_module.trusted_root_file(Path("docker/carstio-vpn.sh")))
        with tempfile.TemporaryDirectory() as directory:
            script = Path(directory) / "vpn-script"
            script.write_text("#!/bin/sh\n", encoding="utf-8")
            self.assertFalse(helper_module.trusted_root_file(script))


class HelperTest(unittest.TestCase):
    def make_helper(self, directory):
        with mock.patch.dict(os.environ, {}, clear=True):
            helper = helper_module.VpnHelper()
        helper.script = Path(directory) / "vpn-script"
        helper.env_file = Path(directory) / ".env.local"
        helper.state_dir = Path(directory) / "state"
        helper.qr_dir = Path(directory) / "qr"
        helper.env_file.write_text("TRUSTED_HOSTS=\n", encoding="utf-8")
        return helper

    def test_peer_credentials_require_the_exact_uid(self):
        connection = mock.Mock()
        connection.getsockopt.return_value = struct.pack("3i", 123, 1000, 1001)
        self.assertTrue(helper_module.peer_allowed(connection, 1000))
        self.assertFalse(helper_module.peer_allowed(connection, 2000))
        connection.getsockopt.return_value = struct.pack("3i", 123, 2000, 1000)
        self.assertFalse(helper_module.peer_allowed(connection, 1000))

    def test_status_requires_the_exact_ownership_marker(self):
        with tempfile.TemporaryDirectory() as directory:
            helper = self.make_helper(directory)
            helper.state_dir.mkdir()
            owner = helper.state_dir / "owner"
            owner.write_text("another-interface\n", encoding="utf-8")
            with mock.patch.object(helper_module.subprocess, "run", return_value=mock.Mock(stdout="active\n")):
                self.assertFalse(helper.status()["configured"])
                owner.write_text("wg-carstio\n", encoding="utf-8")
                self.assertTrue(helper.status()["configured"])

    def test_setup_returns_png_once_and_deletes_temporary_file(self):
        with tempfile.TemporaryDirectory() as directory:
            helper = self.make_helper(directory)
            helper.script.write_text(
                "#!/usr/bin/python3\n"
                "import pathlib, sys\n"
                "path = pathlib.Path(sys.argv[sys.argv.index('--qr-file') + 1])\n"
                "path.write_bytes(b'\\x89PNG\\r\\n\\x1a\\n' + b'test-image')\n",
                encoding="utf-8",
            )
            helper.script.chmod(0o755)
            result = helper.setup("vpn.example.com")
            self.assertTrue(result["ok"])
            self.assertEqual(base64.b64decode(result["qr_png"]), b"\x89PNG\r\n\x1a\ntest-image")
            self.assertEqual(list(helper.qr_dir.iterdir()), [])

    def test_rekey_is_explicit_and_validated(self):
        with tempfile.TemporaryDirectory() as directory:
            helper = self.make_helper(directory)

            def fake_run(arguments):
                path = Path(arguments[arguments.index("--qr-file") + 1])
                path.write_bytes(b"\x89PNG\r\n\x1a\nrekeyed")

            helper.run_script = mock.Mock(side_effect=fake_run)
            helper.setup("vpn.example.com", rekey=True)
            arguments = helper.run_script.call_args.args[0]
            self.assertIn("--rekey", arguments)
            self.assertEqual(list(helper.qr_dir.iterdir()), [])
            with self.assertRaises(helper_module.HelperError):
                helper.dispatch({"action": "setup", "endpoint": "vpn.example.com", "rekey": "yes"})

    def test_failed_script_does_not_return_qr(self):
        with tempfile.TemporaryDirectory() as directory:
            helper = self.make_helper(directory)
            helper.script.write_text("#!/bin/sh\nexit 1\n", encoding="utf-8")
            helper.script.chmod(0o755)
            with self.assertRaises(helper_module.HelperError):
                helper.setup("vpn.example.com")
            self.assertEqual(list(helper.qr_dir.iterdir()), [])

    def test_timeout_signals_the_whole_process_group(self):
        with tempfile.TemporaryDirectory() as directory:
            helper = self.make_helper(directory)
            marker = Path(directory) / "term-marker"
            helper.script.write_text(
                "#!/bin/bash\n"
                "trap 'printf term > \"$1\"; exit 0' TERM\n"
                "sleep 60 &\n"
                "wait $!\n",
                encoding="utf-8",
            )
            helper.script.chmod(0o755)
            started = time.monotonic()
            with self.assertRaisesRegex(helper_module.HelperError, "timed out"):
                helper.run_script([str(marker)], timeout=1)
            self.assertLess(time.monotonic() - started, 5)
            self.assertEqual(marker.read_text(encoding="utf-8"), "term")

    def test_unknown_action_is_rejected(self):
        with tempfile.TemporaryDirectory() as directory:
            helper = self.make_helper(directory)
            with self.assertRaises(helper_module.HelperError):
                helper.dispatch({"action": "shell", "command": "id"})


class ServeTest(unittest.TestCase):
    def test_real_socket_returns_json_and_cleans_up_on_stop(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "helper.sock"
            helper = mock.Mock()
            helper.allowed_uid = os.getuid()
            helper.allowed_gid = os.getgid()
            calls = []

            def dispatch(request):
                calls.append(request)
                if len(calls) == 2:
                    raise helper_module.ServiceStop()
                return {"ok": True, "configured": True, "units": {}}

            helper.dispatch.side_effect = dispatch
            errors = []

            def run_server():
                try:
                    helper_module.serve(path, helper)
                except helper_module.ServiceStop:
                    pass
                except Exception as exc:
                    errors.append(exc)

            with mock.patch.object(helper_module.os, "chown", return_value=None):
                thread = threading.Thread(target=run_server, daemon=True)
                thread.start()
                deadline = time.monotonic() + 3
                while not path.exists() and time.monotonic() < deadline:
                    time.sleep(0.01)
                self.assertTrue(path.exists())

                with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as client:
                    client.settimeout(3)
                    client.connect(str(path))
                    client.sendall(b'{"action":"status"}\n')
                    data = b""
                    while not data.endswith(b"\n"):
                        data += client.recv(4096)
                self.assertEqual(json.loads(data), {"ok": True, "configured": True, "units": {}})

                with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as client:
                    client.settimeout(3)
                    client.connect(str(path))
                    client.sendall(b'{"action":"status"}\n')
                    self.assertEqual(client.recv(4096), b"")
                thread.join(3)

            self.assertFalse(thread.is_alive())
            self.assertEqual(errors, [])
            self.assertEqual(calls, [{"action": "status"}, {"action": "status"}])
            self.assertFalse(path.exists())


if __name__ == "__main__":
    unittest.main()
