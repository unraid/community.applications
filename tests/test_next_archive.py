import hashlib
import os
import re
from unittest import mock
from datetime import date
import importlib.util
from pathlib import Path
import shutil
import subprocess
import tarfile
import tempfile
import unittest

REPO = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('next_archive', REPO / 'scripts/build-next-archive.py')
archive = importlib.util.module_from_spec(spec)
spec.loader.exec_module(archive)


def git(root, *args):
    return subprocess.check_output(['git', '-C', str(root), *args], text=True, stderr=subprocess.DEVNULL).strip()


class ArchiveTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name) / 'repo'
        self.root.mkdir()
        git(self.root, 'init', '-b', 'next')
        git(self.root, 'config', 'user.name', 'Test')
        git(self.root, 'config', 'user.email', 'test@example.invalid')
        git(self.root, 'commit', '--allow-empty', '-m', 'start')
        (self.root / 'scripts').mkdir()
        for name in ['build-next-archive.py', 'create-reproducible-tar.py', 'update-ca-md5.py', 'update-next-plugin.py',
                     'next-changelog.py', 'release.py']:
            shutil.copyfile(REPO / 'scripts' / name, self.root / 'scripts' / name)
        (self.root / 'plugins').mkdir()
        installer = (REPO / 'plugins/community.applications.plg').read_bytes()
        # Older than any date the tests build for.
        installer = re.sub(rb'(<!ENTITY version\s+")[^"]+', rb'\g<1>2026.01.01', installer)
        # The real change log grows and is edited by hand, so tests need a fixed one.
        installer = re.sub(rb'<CHANGES>[ \t]*\r\n.*?(</CHANGES>)', rb'<CHANGES>\r\n###2026.01.01\r\n- Changed: Old release\r\n\r\n\1',
                           installer, flags=re.S)
        (self.root / 'plugins/community.applications.plg').write_bytes(installer)
        (self.root / 'plugins/CHANGES.md').write_text('<!-- notes -->\n')
        self.plugin = self.root / archive.SOURCE / archive.PLUGIN
        self.plugin.mkdir(parents=True)
        (self.plugin / 'Apps.page').write_bytes(b'Application\x00\xff')
        (self.plugin / 'run').write_text('#!/bin/sh\necho works\n')
        (self.plugin / 'run').chmod(0o600)
        for name in ['.DS_Store', '._metadata', 'sftp-config.json']:
            (self.plugin / name).write_text('excluded')
        (self.plugin / '.claude').mkdir()
        (self.plugin / '.claude/local').write_text('excluded')
        self.save_source()

    def save_source(self):
        subprocess.run(['python3', str(self.root / 'scripts/update-ca-md5.py')], cwd=self.root,
                       check=True, stdout=subprocess.DEVNULL)
        git(self.root, 'add', '.')
        git(self.root, 'commit', '-m', 'source fixture')

    def test_layout_ownership_permissions_bytes_and_exclusions(self):
        output = archive.build(self.root)
        with tarfile.open(output, 'r:xz') as package:
            names = package.getnames()
            expected = './usr/local/emhttp/plugins/community.applications/Apps.page'
            self.assertIn(expected, names)
            self.assertFalse(any(name.startswith('./source') or name.startswith('./community.applications') for name in names))
            self.assertFalse(any('.DS_Store' in name or '/._' in name or '.claude' in name or 'sftp-config.json' in name for name in names))
            for member in package.getmembers():
                self.assertEqual((member.uid, member.gid, member.uname, member.gname, member.mode), (0, 0, 'root', 'root', 0o755))
            self.assertEqual(package.extractfile(expected).read(), (self.plugin / 'Apps.page').read_bytes())
            manifest = package.extractfile('./' + str(archive.PLUGIN / 'ca.md5')).read().decode()
            for line in manifest.splitlines():
                digest, name = line.split('  ', 1)
                data = package.extractfile('./' + str(archive.PLUGIN / name[2:])).read()
                self.assertEqual(hashlib.md5(data).hexdigest(), digest)

    def test_repeated_build_and_unrelated_commit_reuse_snapshot(self):
        first = archive.build(self.root)
        original = first.read_bytes()
        stamp = first.stat().st_mtime_ns
        self.assertEqual(archive.build(self.root), first)
        self.assertEqual(first.stat().st_mtime_ns, stamp)
        (self.root / 'notes').write_text('unrelated')
        git(self.root, 'add', 'notes')
        git(self.root, 'commit', '-m', 'unrelated commit')
        self.assertEqual(archive.build(self.root), first)
        self.assertEqual(first.read_bytes(), original)
        (self.plugin / 'run').write_text('new version')
        self.save_source()
        second = archive.build(self.root)
        self.assertNotEqual(second, first)
        self.assertEqual(first.read_bytes(), original)

    def test_dirty_source_fails_and_corrupt_archive_gets_new_revision(self):
        output = archive.build(self.root)
        output.write_bytes(b'corrupt')
        replacement = archive.build(self.root)
        self.assertNotEqual(output, replacement)
        self.assertEqual(output.read_bytes(), b'corrupt')
        (self.plugin / 'run').write_text('not committed')
        with self.assertRaisesRegex(ValueError, 'Commit source changes'):
            archive.build(self.root)

    def test_archive_and_installer_push_and_noop_rerun(self):
        remote = Path(self.temp.name) / 'remote.git'
        git(self.root, 'init', '--bare', str(remote))
        git(self.root, 'remote', 'add', 'origin', str(remote))
        git(self.root, 'push', '-u', 'origin', 'next')
        base = git(self.root, 'rev-parse', 'HEAD')
        (self.root / 'notes').write_text('human staged edit')
        git(self.root, 'add', 'notes')
        script = REPO / 'scripts/refresh-next-archive.sh'
        environment = dict(os.environ, CA_NEXT_MERGE_SHA=git(self.root, 'rev-parse', 'HEAD'))
        subprocess.run(['bash', str(script)], cwd=self.root, check=True, capture_output=True, env=environment)
        head = git(self.root, 'rev-parse', 'HEAD')
        changed = git(self.root, 'diff-tree', '--no-commit-id', '--name-only', '-r', 'HEAD')
        self.assertTrue(changed.startswith('archive/community.applications-'))
        self.assertEqual(len(changed.splitlines()), 3)
        self.assertIn('plugins/community.applications.plg', changed.splitlines())
        self.assertEqual(git(self.root, 'diff', '--cached', '--name-only'), 'notes')
        self.assertEqual(git(remote, 'rev-parse', 'refs/heads/next'), base)
        subprocess.run(['bash', str(script)], cwd=self.root, check=True, capture_output=True, env=environment)
        self.assertEqual(git(self.root, 'rev-parse', 'HEAD'), head)

    def test_date_and_letter_revision_sequence(self):
        first = archive.build(self.root, date(2026, 12, 11))
        self.assertEqual(first.name, 'community.applications-2026.12.11-x86_64-1.txz')
        original = first.read_bytes()
        for text, day, version in [('a', date(2026, 12, 11), '2026.12.11a'),
                                   ('b', date(2026, 12, 11), '2026.12.11b'),
                                   ('next day', date(2026, 12, 12), '2026.12.12')]:
            (self.plugin / 'run').write_text(text)
            self.save_source()
            output = archive.build(self.root, day)
            self.assertEqual(output.name, f'community.applications-{version}-x86_64-1.txz')
        self.assertEqual(first.read_bytes(), original)
        self.assertEqual(archive.build(self.root, date(2026, 12, 13)), output)

    def test_letter_rollover_and_existing_archive_dates(self):
        folder = self.root / 'archive'
        folder.mkdir()
        (folder / 'community.applications-2026.12.11z-x86_64-1.txz').write_bytes(b'prior')
        (folder / 'community.applications-2026.12.11-pr123-x86_64-1.txz').write_bytes(b'preview')
        (folder / 'community.applications-2026.99.99-x86_64-1.txz').write_bytes(b'invalid date')
        output = archive.build(self.root, date(2026, 12, 10))
        self.assertEqual(output.name, 'community.applications-2026.12.12-x86_64-1.txz')

    def test_excluded_metadata_and_normalized_modes_do_not_consume_revision(self):
        first = archive.build(self.root, date(2026, 12, 11))
        original = first.read_bytes()
        (self.plugin / '.DS_Store').write_text('changed metadata')
        with mock.patch.dict(os.environ, {'GIT_AUTHOR_DATE': '2030-01-01T00:00:00Z',
                                          'GIT_COMMITTER_DATE': '2030-01-01T00:00:00Z'}):
            self.save_source()
        self.assertEqual(archive.build(self.root, date(2026, 12, 12)), first)
        (self.plugin / 'run').chmod(0o755)
        with mock.patch.dict(os.environ, {'GIT_AUTHOR_DATE': '2030-01-02T00:00:00Z',
                                          'GIT_COMMITTER_DATE': '2030-01-02T00:00:00Z'}):
            self.save_source()
        self.assertEqual(archive.build(self.root, date(2026, 12, 13)), first)
        self.assertEqual(first.read_bytes(), original)
