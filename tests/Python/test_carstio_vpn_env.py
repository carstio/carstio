import importlib.util
import os
from pathlib import Path
import tempfile
import unittest

MODULE_PATH = Path(__file__).parents[2] / "docker" / "carstio_vpn_env.py"
SPEC = importlib.util.spec_from_file_location("carstio_vpn_env", MODULE_PATH)
env = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(env)


class TrustedHostsTest(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory()
        self.path = Path(self.temporary.name) / ".env.local"
        self.path.write_text(
            "APP_SECRET=test\nTRUSTED_HOSTS='^(carstio\\.local|localhost)$'\n",
            encoding="utf-8",
        )
        os.chmod(self.path, 0o640)

    def tearDown(self):
        self.temporary.cleanup()

    def test_add_is_idempotent_and_remove_preserves_other_alternatives(self):
        self.assertEqual(env.update(self.path, "10.13.13.1", remove=False), "added")
        content = self.path.read_text(encoding="utf-8")
        self.assertIn("carstio\\.local|localhost|10\\.13\\.13\\.1", content)
        self.assertIn("APP_SECRET=test\n", content)
        self.assertEqual(os.stat(self.path).st_mode & 0o777, 0o640)

        self.assertEqual(env.update(self.path, "10.13.13.1", remove=False), "present")
        self.assertEqual(self.path.read_text(encoding="utf-8"), content)

        self.assertEqual(env.update(self.path, "10.13.13.1", remove=True), "removed")
        self.assertEqual(
            self.path.read_text(encoding="utf-8"),
            "APP_SECRET=test\nTRUSTED_HOSTS='^(carstio\\.local|localhost)$'\n",
        )
        self.assertEqual(env.update(self.path, "10.13.13.1", remove=True), "absent")

    def test_remove_last_alternative_restores_empty_setting(self):
        self.path.write_text("TRUSTED_HOSTS='^(10\\.13\\.13\\.1)$'\n", encoding="utf-8")
        self.assertEqual(env.update(self.path, "10.13.13.1", remove=True), "removed")
        self.assertEqual(self.path.read_text(encoding="utf-8"), "TRUSTED_HOSTS=\n")

    def test_empty_setting_can_be_used_and_restored(self):
        self.path.write_text("TRUSTED_HOSTS=\n", encoding="utf-8")
        self.assertEqual(env.update(self.path, "10.13.13.1", remove=False), "added")
        self.assertEqual(
            self.path.read_text(encoding="utf-8"),
            "TRUSTED_HOSTS=^(10\\.13\\.13\\.1)$\n",
        )
        self.assertEqual(env.update(self.path, "10.13.13.1", remove=True), "removed")
        self.assertEqual(self.path.read_text(encoding="utf-8"), "TRUSTED_HOSTS=\n")
        self.assertEqual(env.update(self.path, "10.13.13.1", remove=True), "absent")

    def test_restore_recovers_content_and_mode_even_if_file_is_missing(self):
        backup = Path(self.temporary.name) / "env.before"
        backup.write_text("APP_SECRET=original\nTRUSTED_HOSTS=\n", encoding="utf-8")
        backup.chmod(0o604)
        self.path.write_text("APP_SECRET=changed\nTRUSTED_HOSTS='^(10\\.13\\.13\\.1)$'\n", encoding="utf-8")

        self.assertEqual(env.restore(self.path, backup), "restored")
        self.assertEqual(self.path.read_text(encoding="utf-8"), "APP_SECRET=original\nTRUSTED_HOSTS=\n")
        self.assertEqual(os.stat(self.path).st_mode & 0o777, 0o604)

        self.path.unlink()
        self.assertEqual(env.restore(self.path, backup), "restored")
        self.assertEqual(self.path.read_text(encoding="utf-8"), "APP_SECRET=original\nTRUSTED_HOSTS=\n")
        self.assertEqual(os.stat(self.path).st_mode & 0o777, 0o604)

    def test_unrecognized_format_fails_without_writing(self):
        self.path.write_text("TRUSTED_HOSTS=carstio.local\n", encoding="utf-8")
        before = self.path.read_bytes()
        with self.assertRaises(env.EnvFileError):
            env.update(self.path, "10.13.13.1", remove=False)
        self.assertEqual(self.path.read_bytes(), before)

    def test_missing_or_duplicate_setting_fails(self):
        self.path.write_text("APP_SECRET=test\n", encoding="utf-8")
        with self.assertRaises(env.EnvFileError):
            env.update(self.path, "10.13.13.1", remove=False)
        self.path.write_text("TRUSTED_HOSTS=\nTRUSTED_HOSTS=\n", encoding="utf-8")
        with self.assertRaises(env.EnvFileError):
            env.update(self.path, "10.13.13.1", remove=False)

    def test_invalid_ip_is_rejected(self):
        with self.assertRaises(env.EnvFileError):
            env.update(self.path, "not-an-ip", remove=False)


if __name__ == "__main__":
    unittest.main()
