import importlib.util
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest import mock

MODULE_PATH = Path(__file__).parents[2] / "docker" / "carstio_vpn_firewall.py"
SPEC = importlib.util.spec_from_file_location("carstio_vpn_firewall", MODULE_PATH)
firewall = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(firewall)


def completed(arguments, stdout="", returncode=0):
    return subprocess.CompletedProcess(arguments, returncode, stdout, "")


class FirewallTest(unittest.TestCase):
    def test_owned_handles_match_only_exact_comments(self):
        output = """table inet filter {
 chain input {
  udp dport 51820 accept comment \"carstio-vpn-udp\" # handle 42
  tcp dport 22 accept comment \"carstio-vpn-udp-other\" # handle 43
  tcp dport 80 accept # handle 7
 }
}
"""
        with mock.patch.object(firewall, "run_nft", return_value=completed(["nft"], output)):
            self.assertEqual(firewall.owned_handles("input"), [("carstio-vpn-udp", 42)])

    def test_input_drop_follows_the_two_accepts_in_the_chain(self):
        lines = firewall.insert_lines("wg-carstio", 51820, 8767)
        self.assertIn('input iifname "wg-carstio" drop comment "carstio-vpn-input"', lines[0])
        self.assertIn('iifname != "wg-carstio" udp dport 51820 accept', lines[1])
        self.assertIn('tcp dport 8767 accept', lines[2])
        # nft inserts each rule at the head: final order is HTTP, UDP, drop.

    def test_apply_is_idempotent_and_preserves_unrelated_rules(self):
        calls = []
        transactions = []

        def fake_nft(arguments, check=True):
            calls.append(arguments)
            if arguments[:2] == ["-a", "list"]:
                return completed(arguments, "udp dport 51820 accept comment \"carstio-vpn-udp\" # handle 42\n")
            if arguments[0] == "-f":
                transactions.append(Path(arguments[1]).read_text(encoding="utf-8"))
            return completed(arguments)

        with tempfile.TemporaryDirectory() as directory, mock.patch.object(firewall, "run_nft", side_effect=fake_nft):
            state = Path(directory)
            firewall.apply(state, "wg-carstio", 51820, 8767)
            persistent = (state / "firewall.nft").read_text(encoding="utf-8")

        self.assertIn('iifname "wg-carstio" tcp dport 8767 accept', persistent)
        self.assertIn('iifname "wg-carstio" drop comment "carstio-vpn-forward"', persistent)
        self.assertTrue(any("delete rule inet filter input handle 42" in line for line in transactions))
        self.assertFalse(any("handle 7" in line for line in transactions))
        self.assertTrue(any(arguments[:2] == ["-c", "-f"] for arguments in calls))

    def test_validation_failure_never_applies_transaction(self):
        calls = []

        def fake_nft(arguments, check=True):
            calls.append(arguments)
            if arguments[:2] == ["-a", "list"]:
                return completed(arguments, "")
            if arguments[:2] == ["-c", "-f"]:
                raise firewall.FirewallError("invalid test transaction")
            return completed(arguments)

        with tempfile.TemporaryDirectory() as directory, mock.patch.object(firewall, "run_nft", side_effect=fake_nft):
            with self.assertRaises(firewall.FirewallError):
                firewall.apply(Path(directory), "wg-carstio", 51820, 8767)
        self.assertFalse(any(arguments[0] == "-f" for arguments in calls))

    def test_remove_deletes_only_owned_handles(self):
        transactions = []

        def fake_nft(arguments, check=True):
            if arguments[:2] == ["-a", "list"]:
                return completed(arguments, "iifname \"wg-carstio\" drop comment \"carstio-vpn-forward\" # handle 99\n")
            if arguments[0] == "-f":
                transactions.append(Path(arguments[1]).read_text(encoding="utf-8"))
            return completed(arguments)

        with tempfile.TemporaryDirectory() as directory, mock.patch.object(firewall, "run_nft", side_effect=fake_nft):
            state = Path(directory)
            (state / "firewall.nft").write_text("owned\n", encoding="utf-8")
            firewall.remove(state)
            self.assertFalse((state / "firewall.nft").exists())

        self.assertIn("delete rule inet filter forward handle 99", transactions[0])
        self.assertNotIn("handle 7", transactions[0])


if __name__ == "__main__":
    unittest.main()
