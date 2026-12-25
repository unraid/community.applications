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
        earlier = re.search(rb'<CHANGES>\r\n(.*?</CHANGES>)', stable, re.S)[1]
        self.assertTrue(re.search(rb'<CHANGES>\r\n###2026\.12\.11\r\n(.*?</CHANGES>)', data, re.S)[1].endswith(earlier))
        xml = ET.fromstring(data)
        original = ET.fromstring(stable)
        self.assertEqual(xml.attrib['name'], original.attrib['name'])
        self.assertEqual(xml.attrib['version'], '2026.12.11')
        self.assertEqual(Path(xml.attrib['pluginURL']).name, 'community.applications.plg')
        self.assertEqual(xml.attrib['pluginURL'], 'https://raw.githubusercontent.com/unraid/community.applications/next/plugins/community.applications.plg')
        txz = next(item for item in xml.findall('FILE') if item.find('MD5') is not None)
        self.assertEqual(txz.findtext('MD5'), hashlib.md5(archive.read_bytes()).hexdigest())
        self.assertEqual(txz.findtext('URL'), 'https://raw.githubusercontent.com/unraid/community.applications/next/archive/' + archive.name)
        self.assertEqual(archive.name, 'community.applications-next-2026.12.11-x86_64-1.txz')
        # Saved and removed under the usual name, or upgradepkg would install a second package.
        self.assertEqual(txz.attrib['Name'], '/boot/config/plugins/community.applications/community.applications-2026.12.11-x86_64-1.txz')
        self.assertIn(b'removepkg &name;-&version;-x86_64-1\r\n', data)
        # All installation/removal commands and paths are the stable plugin's.
        self.assertEqual(re.findall(rb'<INLINE>.*?</INLINE>', data, re.S),
                         re.findall(rb'<INLINE>.*?</INLINE>', stable, re.S))

    def test_each_merge_bumps_unchanged_source_and_retries_reuse_version(self):
        first_sha = git(self.root, 'rev-parse', 'HEAD')
        first = plugin.update(self.root, first_sha, date(2026, 12, 11))
        git(self.root, 'add', '.')
        git(self.root, 'commit', '-m', 'publish')
        self.assertEqual(plugin.update(self.root, first_sha, date(2026, 12, 12)), first)
        git(self.root, 'commit', '--allow-empty', '-m', 'another merged PR without source changes')
        second_sha = git(self.root, 'rev-parse', 'HEAD')
        second = plugin.update(self.root, second_sha, date(2026, 12, 11))
        self.assertEqual(second.name, 'community.applications-next-2026.12.11a-x86_64-1.txz')
        self.assertEqual(first.read_bytes(), second.read_bytes())
        current = (self.root / plugin.MANIFEST).read_bytes()
        self.assertEqual(plugin.update(self.root, second_sha, date(2026, 12, 12)), second)
        self.assertEqual(plugin.update(self.root, first_sha, date(2026, 12, 12)), second)
        self.assertEqual((self.root / plugin.MANIFEST).read_bytes(), current)

    def test_releases_do_not_affect_the_version(self):
        folder = self.root / 'archive'
        folder.mkdir()
        (folder / 'community.applications-2026.12.11-x86_64-1.txz').write_bytes(b'release')
        built = plugin.update(self.root, git(self.root, 'rev-parse', 'HEAD'), date(2026, 12, 11))
        self.assertEqual(built.name, 'community.applications-next-2026.12.11-x86_64-1.txz')

    def test_version_is_newer_than_an_installed_package_with_the_old_name(self):
        installer = self.root / plugin.MANIFEST
        installer.write_bytes(installer.read_bytes().replace(b'2026.01.01', b'2026.12.11'))
        git(self.root, 'commit', '-am', 'package with the old name')
        built = plugin.update(self.root, git(self.root, 'rev-parse', 'HEAD'), date(2026, 12, 11))
        self.assertEqual(built.name, 'community.applications-next-2026.12.11a-x86_64-1.txz')

    def test_revision_rollover_is_newer_for_unraid(self):
        sha = git(self.root, 'rev-parse', 'HEAD')
        first = plugin.update(self.root, sha, date(2026, 12, 11))
        first.rename(first.with_name('community.applications-next-2026.12.11z-x86_64-1.txz'))
        git(self.root, 'commit', '--allow-empty', '-m', 'another PR')
        output = plugin.update(self.root, git(self.root, 'rev-parse', 'HEAD'), date(2026, 12, 11))
        version = ET.fromstring((self.root / plugin.MANIFEST).read_bytes()).attrib['version']
        self.assertGreater(version, '2026.12.11z')
        self.assertEqual(version, '2026.12.12')
        self.assertIn(version, output.name)

    def test_invalid_merge_sha_fails_before_writing(self):
        before = (self.root / plugin.MANIFEST).read_bytes()
        with self.assertRaises(ValueError):
            plugin.update(self.root, 'not-a-sha')
        self.assertEqual(before, (self.root / plugin.MANIFEST).read_bytes())
        self.assertFalse((self.root / 'archive').exists())


class ChangeLogTests(unittest.TestCase):
    save_source = fixtures.ArchiveTests.save_source
    BRANCH = plugin.changelog.BRANCH

    def setUp(self):
        fixtures.ArchiveTests.setUp(self)
        self.before = self.log()
        self.day = 10
        self.package(self.merge(1, 'feat: first package'))
        self.merge_package()

    def log(self):
        data = (self.root / plugin.MANIFEST).read_bytes()
        ET.fromstring(data)
        return re.search(rb'<CHANGES>[ \t]*\r\n(.*?)</CHANGES>', data, re.S)[1].decode()

    def newest(self):
        return self.log().split('\r\n\r\n')[0].split('\r\n')

    def merge(self, number, title, source=True, branch=None):
        branch = branch or f'topic/{number}'
        git(self.root, 'checkout', '-q', '-B', branch, 'next')
        if source:
            (self.plugin / f'file{number}').write_text(title)
            self.save_source()
        else:
            git(self.root, 'commit', '--allow-empty', '-m', 'docs')
        git(self.root, 'checkout', '-q', 'next')
        git(self.root, 'merge', '--no-ff', '-m', f'Merge pull request #{number} from unraid/{branch}', '-m', title, branch)
        return git(self.root, 'rev-parse', 'HEAD')

    def package(self, sha):
        """Generate the package on next's head and publish it to the package branch."""
        git(self.root, 'checkout', '-q', '--detach', 'next')
        self.day += 1
        plugin.update(self.root, sha, date(2026, 12, self.day))
        git(self.root, 'add', '.')
        git(self.root, 'commit', '-m', 'chore: update next Community Applications package')
        git(self.root, 'update-ref', f'refs/remotes/{self.BRANCH}', 'HEAD')

    def edit(self, old, new):
        path = self.root / plugin.MANIFEST
        data = path.read_bytes()
        self.assertEqual(data.count(old), 1)
        path.write_bytes(data.replace(old, new))
        git(self.root, 'commit', '-am', 'edit the change log')
        git(self.root, 'update-ref', f'refs/remotes/{self.BRANCH}', 'HEAD')

    def merge_package(self, squash=False):
        git(self.root, 'checkout', '-q', 'next')
        if squash:
            git(self.root, 'merge', '--squash', self.BRANCH)
            git(self.root, 'commit', '-m', 'chore(next): update package and installer (#900)')
        else:
            git(self.root, 'merge', '--no-ff', '-m', 'Merge pull request #900 from unraid/automation/next-package',
                '-m', 'chore(next): update package and installer', self.BRANCH)

    def test_entry_comes_from_titles_and_keeps_the_earlier_log(self):
        self.assertEqual(self.log(), '###2026.12.11\r\n- Added: First package\r\n\r\n' + self.before)

    def test_open_package_collects_merges_and_keeps_edits(self):
        self.package(self.merge(2, 'fix(apps): keep a & b <visible>'))
        self.assertEqual(self.newest(), ['###2026.12.12', '- Fixed: Keep a &amp;amp; b &amp;lt;visible&amp;gt;'])
        self.edit(b'- Fixed: Keep a &amp;amp; b &amp;lt;visible&amp;gt;', b'- Fixed: Reworded & <shorter>')
        self.package(self.merge(3, 'perf: load faster'))
        self.assertEqual(self.newest(), ['###2026.12.13', '- Fixed: Reworded &amp; &lt;shorter&gt;', '- Changed: Load faster'])
        self.assertEqual(self.log().count('###2026.12.12'), 0)

    def test_merged_package_starts_a_new_entry(self):
        for squash in (False, True):
            with self.subTest(squash=squash):
                number = 20 + squash
                self.package(self.merge(number, f'fix: change {number}'))
                self.merge_package(squash)
                self.package(self.merge(number + 10, f'fix: change {number + 10}'))
                self.assertEqual(self.newest()[1:], [f'- Fixed: Change {number + 10}'])
                self.merge_package()
                self.assertEqual(self.log().count(f'Change {number}\r\n'), 1)

    def test_merge_that_landed_while_a_package_was_open_is_not_lost(self):
        self.package(self.merge(2, 'fix: in the package'))
        self.merge(3, 'fix: just missed it')
        self.merge_package()
        self.package(self.merge(4, 'fix: later'))
        self.assertEqual(self.newest()[1:], ['- Fixed: Just missed it', '- Fixed: Later'])

    def test_merges_that_change_nothing_installed_are_not_listed(self):
        self.package(self.merge(2, 'docs: explain it', source=False))
        self.assertEqual(self.newest()[1:], ['- Chore: Internal maintenance'])
        self.package(self.merge(3, 'fix: a real change'))
        self.assertEqual(self.newest()[1:], ['- Fixed: A real change'])

    def test_package_branch_without_an_entry_is_listed_from_the_last_package(self):
        self.package(self.merge(2, 'fix: made before entries existed'))
        entry = '\r\n'.join(self.newest() + ['', '']).encode()
        self.edit(entry, b'')
        self.package(self.merge(3, 'fix: later'))
        self.assertEqual(self.newest()[1:], ['- Fixed: Made before entries existed', '- Fixed: Later'])

    def test_retry_does_not_repeat_the_entry(self):
        sha = self.merge(2, 'fix: once')
        self.package(sha)
        first = self.newest()[1:]
        self.package(sha)
        self.assertEqual(self.newest()[1:], first)
        self.merge_package()
        log = self.log()
        plugin.update(self.root, sha, date(2026, 12, 30))
        self.assertEqual(self.log(), log)

    def test_headings_inside_an_edited_entry_are_kept(self):
        self.package(self.merge(2, 'fix: two'))
        self.edit(b'- Fixed: Two', b'- Fixed: Two\r\n### Other\r\n#### More\r\n- Fixed: By hand')
        self.package(self.merge(3, 'fix: three'))
        self.assertEqual(self.newest()[1:], ['- Fixed: Two', '### Other', '#### More', '- Fixed: By hand', '- Fixed: Three'])

    def test_package_branch_from_before_the_last_package_is_not_reused(self):
        self.package(self.merge(2, 'fix: two'))
        first = git(self.root, 'rev-parse', 'HEAD')
        self.package(self.merge(3, 'fix: three'))
        late = git(self.root, 'rev-parse', 'HEAD')
        git(self.root, 'update-ref', f'refs/remotes/{self.BRANCH}', first)
        self.merge_package()
        git(self.root, 'update-ref', f'refs/remotes/{self.BRANCH}', late)
        self.package(self.merge(4, 'fix: four'))
        self.assertEqual(self.newest()[1:], ['- Fixed: Three', '- Fixed: Four'])

    def test_lost_marker_is_found_in_the_history(self):
        git(self.root, 'checkout', '-q', 'next')
        path = self.root / plugin.MANIFEST
        path.write_bytes(re.sub(plugin.MARKER + rb'\r\n', b'', path.read_bytes()))
        git(self.root, 'commit', '-am', 'installer without the marker')
        self.merge(2, 'fix: two')
        self.package(self.merge(3, 'fix: three'))
        self.assertEqual(self.newest()[1:], ['- Fixed: Two', '- Fixed: Three'])

    def test_packaging_an_older_merge_again_keeps_the_newer_entry(self):
        older = self.merge(2, 'fix: two')
        self.package(self.merge(3, 'fix: three'))
        self.edit(b'- Fixed: Three', b'- Fixed: Reworded')
        self.package(older)
        self.assertEqual(self.newest()[1:], ['- Fixed: Two', '- Fixed: Reworded'])
        self.package(self.merge(4, 'fix: four'))
        self.assertEqual(self.newest()[1:], ['- Fixed: Two', '- Fixed: Reworded', '- Fixed: Four'])

    def test_changes_file_is_moved_into_the_installer_and_emptied(self):
        def write(text):
            git(self.root, 'checkout', '-q', 'next')
            (self.root / 'plugins/CHANGES.md').write_text('<!-- notes -->\n\n' + text)
            git(self.root, 'commit', '-am', 'chore: notes')

        before = self.log()
        write('- Added: Today\n- Fixed: Two\n')
        self.package(self.merge(2, 'fix: two'))
        self.assertEqual(self.log(), '###2026.12.12\r\n- Added: Today\r\n- Fixed: Two\r\n\r\n' + before)
        self.assertEqual(plugin.changelog.written(self.root, 'HEAD'), [])
        self.edit(b'- Added: Today', b'- Added: Reworded')
        self.package(self.merge(3, 'fix: three'))
        self.assertEqual(self.log(), '###2026.12.13\r\n- Added: Reworded\r\n- Fixed: Two\r\n- Fixed: Three\r\n\r\n' + before)
        self.merge_package()
        self.package(self.merge(4, 'fix: four'))
        self.assertTrue(self.log().startswith('###2026.12.14\r\n- Fixed: Four\r\n\r\n###2026.12.13\r\n'))

    def test_open_entry_is_kept_when_next_has_no_earlier_entries(self):
        git(self.root, 'checkout', '-q', 'next')
        path = self.root / plugin.MANIFEST
        path.write_bytes(re.sub(rb'(<CHANGES>\r\n).*?(</CHANGES>)', rb'\1\2', path.read_bytes(), flags=re.S))
        git(self.root, 'commit', '-am', 'empty change log')
        for number, title in ((2, 'fix: two'), (3, 'fix: three'), (4, 'fix: four')):
            self.package(self.merge(number, title))
        self.assertEqual(self.newest()[1:], ['- Fixed: Two', '- Fixed: Three', '- Fixed: Four'])

    def test_spaces_after_the_change_log_tag_are_harmless(self):
        spaces = lambda: self.edit(b'<CHANGES>\r\n', b'<CHANGES> \r\n')
        self.package(self.merge(2, 'fix: two'))
        spaces()
        self.edit(b'- Fixed: Two', b'- Fixed: Reworded')
        self.package(self.merge(3, 'fix: three'))
        self.assertEqual(self.newest()[1:], ['- Fixed: Reworded', '- Fixed: Three'])
        # The spaces can also reach next itself.
        spaces()
        self.merge_package()
        self.package(self.merge(4, 'fix: four'))
        self.assertEqual(self.newest()[1:], ['- Fixed: Four'])

    def test_edits_are_kept_when_next_loses_its_marker(self):
        self.package(self.merge(2, 'fix: two'))
        self.edit(b'- Fixed: Two', b'- Fixed: Reworded')
        git(self.root, 'checkout', '-q', 'next')
        path = self.root / plugin.MANIFEST
        path.write_bytes(re.sub(plugin.MARKER + rb'\r\n', b'', path.read_bytes()))
        git(self.root, 'commit', '-am', 'installer without the marker')
        self.package(self.merge(3, 'fix: three'))
        self.assertEqual(self.newest()[1:], ['- Fixed: Reworded', '- Fixed: Three'])
        self.edit(b'- Fixed: Three', b'- Fixed: Also reworded')
        self.package(self.merge(4, 'fix: four'))
        self.assertEqual(self.newest()[1:], ['- Fixed: Reworded', '- Fixed: Also reworded', '- Fixed: Four'])
