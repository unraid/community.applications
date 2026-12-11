import hashlib
import importlib.util
from pathlib import Path
from datetime import date
import re
import unittest
import xml.etree.ElementTree as ET
import test_next_archive as fixtures

git, REPO = fixtures.git, fixtures.REPO

spec = importlib.util.spec_from_file_location('next_plugin', REPO / 'scripts/update-next-plugin.py')
plugin = importlib.util.module_from_spec(spec)
spec.loader.exec_module(plugin)


class PluginTests(unittest.TestCase):
    setUp = fixtures.ArchiveTests.setUp
    save_source = fixtures.ArchiveTests.save_source

    def test_manifest_matches_archive_and_preserves_plugin_and_changelog(self):
        sha = git(self.root, 'rev-parse', 'HEAD')
        stable = (self.root / 'plugins/community.applications.plg').read_bytes()
        archive = plugin.update(self.root, sha, date(2026, 12, 11))
        data = (self.root / plugin.MANIFEST).read_bytes()
        self.assertEqual(re.search(rb'<CHANGES>.*?</CHANGES>', data, re.S)[0],
                         re.search(rb'<CHANGES>.*?</CHANGES>', stable, re.S)[0])
        xml = ET.fromstring(data)
        original = ET.fromstring(stable)
        self.assertEqual(xml.attrib['name'], original.attrib['name'])
        self.assertEqual(xml.attrib['version'], '2026.12.11')
        self.assertEqual(Path(xml.attrib['pluginURL']).name, 'community.applications-next.plg')
        self.assertEqual(xml.attrib['pluginURL'], 'https://raw.githubusercontent.com/unraid/community.applications/next/plugins/community.applications-next.plg')
        txz = next(item for item in xml.findall('FILE') if item.find('MD5') is not None)
        self.assertEqual(txz.findtext('MD5'), hashlib.md5(archive.read_bytes()).hexdigest())
        self.assertEqual(txz.findtext('URL'), 'https://raw.githubusercontent.com/unraid/community.applications/next/archive/' + archive.name)
        self.assertTrue(txz.attrib['Name'].endswith('/' + archive.name))
        # Only pre-install gains migration; other commands and paths are unchanged.
        self.assertEqual(re.findall(rb'<INLINE>.*?</INLINE>', data, re.S)[1:],
                         re.findall(rb'<INLINE>.*?</INLINE>', stable, re.S)[1:])
        self.assertEqual((self.root / 'plugins/community.applications.plg').read_bytes(), stable)
        migration = (self.root / 'scripts/next-plugin-preinstall.php').read_bytes().removeprefix(b'<?php\n')
        self.assertIn(migration.replace(b'\n', b'\r\n'), data)
        self.assertIn(b'plugin remove community.applications.plg', data)

    def test_each_merge_bumps_unchanged_source_and_retries_reuse_version(self):
        first_sha = git(self.root, 'rev-parse', 'HEAD')
        first = plugin.update(self.root, first_sha, date(2026, 12, 11))
        git(self.root, 'add', '.')
        git(self.root, 'commit', '-m', 'publish')
        self.assertEqual(plugin.update(self.root, first_sha, date(2026, 12, 12)), first)
        git(self.root, 'commit', '--allow-empty', '-m', 'another merged PR without source changes')
        second_sha = git(self.root, 'rev-parse', 'HEAD')
        second = plugin.update(self.root, second_sha, date(2026, 12, 11))
        self.assertEqual(second.name, 'community.applications-2026.12.11a-x86_64-1.txz')
        self.assertEqual(first.read_bytes(), second.read_bytes())
        current = (self.root / plugin.MANIFEST).read_bytes()
        self.assertEqual(plugin.update(self.root, second_sha, date(2026, 12, 12)), second)
        self.assertEqual(plugin.update(self.root, first_sha, date(2026, 12, 12)), second)
        self.assertEqual((self.root / plugin.MANIFEST).read_bytes(), current)

    def test_revision_rollover_is_newer_for_unraid(self):
        sha = git(self.root, 'rev-parse', 'HEAD')
        first = plugin.update(self.root, sha, date(2026, 12, 11))
        first.rename(first.with_name('community.applications-2026.12.11z-x86_64-1.txz'))
        git(self.root, 'commit', '--allow-empty', '-m', 'another PR')
        output = plugin.update(self.root, git(self.root, 'rev-parse', 'HEAD'), date(2026, 12, 11))
        version = ET.fromstring((self.root / plugin.MANIFEST).read_bytes()).attrib['version']
        self.assertGreater(version, '2026.12.11z')
        self.assertEqual(version, '2026.12.12')
        self.assertIn(version, output.name)

    def test_invalid_merge_sha_fails_before_writing(self):
        before = (self.root / 'plugins/community.applications.plg').read_bytes()
        with self.assertRaises(ValueError):
            plugin.update(self.root, 'not-a-sha')
        self.assertFalse((self.root / plugin.MANIFEST).exists())
        self.assertEqual(before, (self.root / 'plugins/community.applications.plg').read_bytes())
        self.assertFalse((self.root / 'archive').exists())
