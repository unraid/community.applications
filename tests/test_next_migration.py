import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

REPO = Path(__file__).resolve().parents[1]


class MigrationTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='ca-migration-')
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.settings = self.root / 'boot/community.applications'
        self.backup = self.root / 'boot/community.applications-next'
        self.settings.mkdir(parents=True)
        (self.settings / 'settings.cfg').write_text('user settings')
        (self.settings / '.hidden').write_text('hidden settings')
        (self.root / 'registered').mkdir()
        (self.root / 'registered/community.applications.plg').touch()
        manager = self.root / 'plugin'
        manager.write_text('''#!/usr/bin/env python3
import os, pathlib, shutil, sys
root = pathlib.Path(__file__).parent
assert sys.argv[1:] == ['remove', 'community.applications.plg']
assert (root / 'boot/community.applications-next/settings.cfg').read_text() == 'user settings'
(root / 'removed').touch()
shutil.rmtree(root / 'boot/community.applications')
(root / 'registered/community.applications.plg').unlink()
sys.exit(int(os.environ.get('REMOVE_STATUS', '0')))
''')
        manager.chmod(0o755)
        snippet = (REPO / 'scripts/next-plugin-preinstall.php').read_text()
        snippet = snippet.replace('/boot/config/plugins', str(self.root / 'boot'))
        snippet = snippet.replace('/var/log/plugins', str(self.root / 'registered'))
        snippet = snippet.replace('/usr/local/emhttp/plugins/dynamix.plugin.manager/scripts/plugin', str(manager))
        self.script = self.root / 'migration.php'
        self.script.write_text(snippet)

    def run_migration(self, **env):
        return subprocess.run(['php', str(self.script)], capture_output=True, text=True,
                              env=dict(os.environ, **env))

    def test_backup_precedes_remove_and_settings_are_restored(self):
        result = self.run_migration()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertTrue((self.root / 'removed').exists())
        for name in ['settings.cfg', '.hidden']:
            self.assertEqual((self.settings / name).read_bytes(), (self.backup / name).read_bytes())
        (self.settings / 'settings.cfg').write_text('new next settings')
        self.assertEqual(self.run_migration().returncode, 0)
        self.assertEqual((self.settings / 'settings.cfg').read_text(), 'new next settings')
        self.assertEqual((self.backup / 'settings.cfg').read_text(), 'user settings')

    def test_backup_failure_does_not_remove_original(self):
        self.backup.write_text('cannot create directory')
        self.assertNotEqual(self.run_migration().returncode, 0)
        self.assertFalse((self.root / 'removed').exists())
        self.assertEqual((self.settings / 'settings.cfg').read_text(), 'user settings')

    def test_failed_remove_restores_settings_and_stops_install(self):
        self.assertNotEqual(self.run_migration(REMOVE_STATUS='1').returncode, 0)
        self.assertEqual((self.settings / 'settings.cfg').read_text(), 'user settings')
        self.assertTrue(self.backup.is_dir())

    def test_no_original_registration_does_not_touch_settings(self):
        (self.root / 'registered/community.applications.plg').unlink()
        self.assertEqual(self.run_migration().returncode, 0)
        self.assertFalse(self.backup.exists())
        self.assertFalse((self.root / 'removed').exists())
