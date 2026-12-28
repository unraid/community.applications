from datetime import date
from pathlib import Path
import hashlib
import importlib.util
import lzma
import re
import shutil
import subprocess
import tempfile
import unittest
import xml.etree.ElementTree as ElementTree

import chatty

REPO = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('release', REPO / 'scripts/release.py')
release = importlib.util.module_from_spec(spec)
spec.loader.exec_module(release)
INSTALLER = '''<?xml version='1.0' standalone='yes'?>
<!DOCTYPE PLUGIN [
<!ENTITY name "community.applications">
<!ENTITY version   "2026.01.01">
<!ENTITY md5       "00000000000000000000000000000000">
<!ENTITY github    "unraid/community.applications">
<!ENTITY pluginURL "https://raw.githubusercontent.com/&github;/master/plugins/&name;.plg">
]>

<PLUGIN name="&name;" version="&version;" pluginURL="&pluginURL;">
<CHANGES>
###2026.01.01
- Changed: Old release

</CHANGES>
<URL>https://raw.githubusercontent.com/&github;/master/archive/&name;-&version;-x86_64-1.txz</URL>
<INLINE>script</INLINE>
</PLUGIN>
'''.replace('\n', '\r\n').encode()


class ReleaseTests(chatty.TestCase):
	def setUp(self):
		temporary = tempfile.TemporaryDirectory()
		self.addCleanup(temporary.cleanup)
		self.root = Path(temporary.name).resolve()
		self.git('init', '-q', '-b', 'master')
		for key, value in {'user.name': 'Test', 'user.email': 'test@example.invalid', 'core.autocrlf': 'false',
				'commit.gpgsign': 'false'}.items():
			self.git('config', key, value)
		self.plugin = self.root / release.PAYLOAD
		for folder in ('scripts', 'archive', 'plugins', release.PAYLOAD):
			(self.root / folder).mkdir(parents=True)
		for name in ('build-next-archive.py', 'create-reproducible-tar.py', 'update-ca-md5.py'):
			shutil.copyfile(REPO / 'scripts' / name, self.root / 'scripts' / name)
		(self.root / '.gitattributes').write_text('* text=auto\n')
		(self.root / 'archive/old.txz').write_bytes(b'old')
		(self.plugin / 'Apps.page').write_text('start\n')
		(self.plugin / 'ca.md5').write_text('stale\n')
		self.notes = self.root / release.NOTES
		self.notes.write_text('# Community Applications — Pending Changes\n\n- Added: Never released\n')
		self.write_installer(INSTALLER)
		self.git('add', '-A')
		self.git('commit', '-q', '-m', 'base')
		self.git('branch', 'beta')
		self.day = 1

	def git(self, *args):
		return subprocess.check_output(['git', '-C', str(self.root), *args], text=True, stderr=subprocess.PIPE).strip()

	def write_installer(self, data):
		release.stage(self.root, release.INSTALLER, data)

	def merge(self, number, title, source=None, into='beta', branch=None, change=None):
		if not branch:
			branch = f'topic/{number}'
			self.git('checkout', '-q', '-B', branch, into)
			if source:
				(self.plugin / f'file{number}').write_text(source)
			if change:
				change()
			self.git('add', '-A')
			self.git('commit', '-q', '--allow-empty', '-m', 'work')
		self.git('checkout', '-q', into)
		self.git('merge', '-q', '--no-ff', '-m', f'Merge pull request #{number} from unraid/{branch}', '-m', title, branch)

	def update_release(self):
		"""What the release-pr job does, followed by the check on master."""
		self.git('checkout', '-q', 'beta')
		if not release.release(self.root, 'beta', 'master', 'automation/release'):
			return False
		self.git('branch', '-f', 'automation/release', 'HEAD')
		release.check_release(self.root, 'beta', 'master')
		return True

	def merge_release(self):
		self.merge(900, 'chore: release beta to master', into='master', branch='automation/release')
		self.git('branch', '-D', 'automation/release')

	def update_package(self, **options):
		"""What the package-pr job does, followed by the check on master."""
		self.day += 1
		self.git('checkout', '-q', 'master')
		self.git('checkout', '-q', '-B', 'automation/package')
		archive = release.package(self.root, build_day=date(2026, 1, self.day), **{'beta': 'beta', **options})
		if archive:
			self.git('commit', '-q', '-m', 'build: package')
			release.check_package(self.root, 'beta', 'master')
		return archive

	def merge_package(self):
		self.merge(901, 'build: release', into='master', branch='automation/package')

	def edit_notes(self, old, new):
		self.git('checkout', '-q', 'automation/release')
		self.assertIn(old, self.notes.read_text())
		self.notes.write_text(self.notes.read_text().replace(old, new))
		self.git('commit', '-qam', 'edit notes')

	def lines(self, ref='automation/release'):
		return release.notes(self.root, ref)

	def installer(self, ref='HEAD'):
		return release.show(self.root, ref, release.INSTALLER)

	def entries(self, ref='HEAD'):
		return re.findall(r'^(?:###|- ).*$', release.CHANGES.search(self.installer(ref))[2].decode().replace('\r\n', '\n'), re.M)

	def test_a_full_release_then_nothing_more(self):
		self.merge(7, 'fix(apps): see [the guide](https://example.com/x) for `a & b` <c> (#6)', 'one')
		self.merge(8, 'ci: tooling only')
		self.assertTrue(self.update_release())
		self.assertEqual(self.lines(), ['- Fixed: See the guide for a &amp; b &lt;c&gt;'])
		self.assertEqual(self.git('diff', '--name-only', 'master', 'automation/release', '--', 'archive', release.INSTALLER), '')
		self.merge(9, 'feat: show badges (beta)', 'two')
		self.update_release()
		self.merge_release()

		archive = self.update_package()
		self.assertEqual(archive.name, 'community.applications-2026.01.02-x86_64-1.txz')
		self.assertEqual(self.entries(), ['###2026.01.02', '- Fixed: See the guide for a &amp;amp; b &amp;lt;c&amp;gt;',
			'- Added: Show badges', '###2026.01.01', '- Changed: Old release'])
		data = self.installer()
		self.assertEqual(data.count(b'\n'), data.count(b'\r\n'))
		self.assertIn(hashlib.md5(archive.read_bytes()).hexdigest().encode(), data)
		self.assertIn('a &amp; b &lt;c&gt;', ElementTree.fromstring(data).find('CHANGES').text)
		self.assertEqual(self.notes.read_text(), release.HEADER)

		self.merge_package()
		self.assertIsNone(self.update_package())
		self.assertFalse(self.update_release())

	def test_edited_notes_survive_later_merges(self):
		self.merge(7, 'fix: one', 'one')
		self.merge(8, 'fix: one again', 'two')
		self.update_release()
		self.edit_notes('- Fixed: One\n- Fixed: One again', '- Fixed: Concise\n  second line')
		self.merge(9, 'feat: two', 'three')
		self.update_release()
		self.assertEqual(self.lines(), ['- Fixed: Concise', '  second line', '- Added: Two'])

	def test_next_release_picks_up_the_package_without_repeating_lines(self):
		self.merge(7, 'fix: one', 'one')
		self.update_release()
		self.merge_release()
		self.update_package()
		self.merge(8, 'fix: two', 'two')
		self.update_release()
		self.assertEqual(self.lines(), ['- Fixed: One', '- Fixed: Two'])
		self.merge_package()
		self.update_release()
		self.assertEqual(self.lines(), ['- Fixed: Two'])
		self.merge_release()
		self.update_package()
		self.assertEqual(self.entries()[:5],
			['###2026.01.03', '- Fixed: Two', '###2026.01.02', '- Fixed: One', '###2026.01.01'])

	def test_second_release_before_the_package_merges_gives_one_entry(self):
		self.merge(7, 'fix: one', 'one')
		self.update_release()
		self.merge_release()
		self.update_package()
		self.merge(8, 'fix: two', 'two')
		self.update_release()
		self.merge_release()
		self.update_package()
		self.assertEqual(self.entries()[:4], ['###2026.01.03', '- Fixed: One', '- Fixed: Two', '###2026.01.01'])

	def test_second_release_on_the_same_day_gets_a_letter(self):
		for number, version in ((7, '2026.01.02'), (8, '2026.01.02a')):
			self.day = 1
			self.merge(number, f'fix: change {number}', str(number))
			self.update_release()
			self.merge_release()
			self.assertEqual(self.update_package().name, f'community.applications-{version}-x86_64-1.txz')
			self.merge_package()

	def test_promotion_from_next_keeps_script_changes_but_not_its_releases(self):
		self.git('checkout', '-q', '-b', 'next', 'beta')
		(self.plugin / 'Apps.page').write_text('from next')
		(self.root / 'archive/community.applications-next-2026.01.02-x86_64-1.txz').write_bytes(b'next')
		(self.root / 'archive/community.applications-2026.01.02-x86_64-1.txz').write_bytes(b'old name on next')
		self.write_installer(INSTALLER.replace(b';/master/archive/&name;-', b';/next/archive/&name;-next-').replace(b';/master/', b';/next/').replace(b'"2026.01.01"', b'"2026.01.02"')
			.replace(b'<PLUGIN ', b'<!-- next-merge: ' + b'a' * 40 + b' -->\r\n<PLUGIN ').replace(b'script', b'new script'))
		self.git('add', '-A')
		self.git('commit', '-q', '-m', 'feat: squashed change (#20)')
		for ref in ('next', 'automation/next-package'):
			self.git('update-ref', f'refs/remotes/origin/{ref}', 'next')
		self.merge(21, 'chore: promote next to beta', branch='next')
		self.update_release()
		self.assertEqual(self.lines(), ['- Added: Squashed change'])
		self.assertEqual(self.installer(), INSTALLER)
		self.assertEqual(self.git('ls-tree', '--name-only', 'HEAD:archive'), 'old.txz')
		self.merge_release()
		# next already has a package with this version; only releases on master count.
		self.assertEqual(self.update_package().name, 'community.applications-2026.01.02-x86_64-1.txz')
		self.assertIn(b'<INLINE>new script</INLINE>', self.installer())
		self.assertNotIn(b'next', self.installer())

	def test_unknown_download_address_stops_the_package(self):
		self.merge(7, 'fix: one', 'one', change=lambda: self.write_installer(INSTALLER.replace(b'/master/archive/', b'/next/archive/other-')))
		self.update_release()
		self.merge_release()
		with self.assertRaisesRegex(ValueError, 'download the package from master'):
			self.update_package()

	def test_script_only_change_still_gets_a_new_version(self):
		self.merge(7, 'fix: one', 'one')
		self.update_release()
		self.merge_release()
		self.update_package()
		self.merge_package()
		# Another xz version makes different bytes from the same files.
		self.git('checkout', '-q', 'master')
		archive = self.root / 'archive/community.applications-2026.01.02-x86_64-1.txz'
		archive.write_bytes(lzma.compress(lzma.decompress(archive.read_bytes()), preset=0))
		self.write_installer(release.MD5.sub(lambda match: match[1] + release.digest(archive) + match[3], self.installer()))
		self.git('add', '-A')
		self.git('commit', '-q', '-m', 'recompressed')
		self.merge(8, 'fix: installer', change=lambda: self.write_installer(self.installer().replace(b'script', b'new script')))
		self.assertTrue(self.update_release())
		self.assertEqual(self.lines(), ['- Fixed: Installer'])
		self.merge_release()
		self.assertIn('2026.01.03', self.update_package().name)
		self.assertIn(b'<INLINE>new script</INLINE>', self.installer())
		self.merge_package()
		self.assertIsNone(self.update_package())

	def test_replacing_the_whole_notes_file_is_an_edit(self):
		self.merge(7, 'fix: one', 'one')
		self.update_release()
		self.git('checkout', '-q', 'automation/release')
		self.notes.write_text('- Fixed: Everything in one line\n')
		self.git('commit', '-qam', 'rewrite')
		release.check_release(self.root, 'beta', 'master')
		self.merge(8, 'fix: two', 'two')
		self.update_release()
		self.assertEqual(self.lines(), ['- Fixed: Everything in one line', '- Fixed: Two'])
		self.assertTrue(self.notes.read_text().startswith(release.HEADER))

	def test_squashed_and_rebased_changes_are_listed_once(self):
		self.git('checkout', '-q', 'beta')
		(self.plugin / 'Apps.page').write_text('rebased')
		self.git('commit', '-qam', 'fix(apps): rebased change')
		self.merge(7, 'feat: merged change', 'one')
		(self.plugin / 'Apps.page').write_text('squashed')
		self.git('commit', '-qam', 'fix(apps): stop a crash (#300)')
		self.update_release()
		self.assertEqual(self.lines(), ['- Fixed: Rebased change', '- Added: Merged change', '- Fixed: Stop a crash'])

	def test_source_conflict_with_master_is_reported(self):
		self.merge(7, 'fix: one', change=lambda: (self.plugin / 'Apps.page').write_text('beta'))
		self.git('checkout', '-q', 'master')
		(self.plugin / 'Apps.page').write_text('master')
		self.git('commit', '-qam', 'hotfix')
		with self.assertRaisesRegex(ValueError, 'conflicts in: .*Apps.page'):
			self.update_release()

	def test_release_check_rejects_anything_beta_does_not_have(self):
		self.merge(7, 'fix: one', 'one')
		self.update_release()
		good = self.git('rev-parse', 'automation/release')
		for path, reason in ((release.PAYLOAD / 'extra.php', 'differ from beta'), (Path('archive/x.txz'), 'must not change packages'),
				(Path(release.INSTALLER), 'must not change the installer')):
			with self.subTest(path=path):
				self.git('checkout', '-q', '--detach', good)
				(self.root / path).write_text('changed')
				self.git('add', '-A')
				self.git('commit', '-q', '-m', 'sneak')
				with self.assertRaisesRegex(ValueError, reason):
					release.check_release(self.root, 'beta', 'master')

	def test_package_check_rejects_anything_but_the_built_package(self):
		self.merge(7, 'fix: one', 'one')
		self.update_release()
		self.merge_release()
		archive = self.update_package()
		good = self.git('rev-parse', 'HEAD')
		installer = self.installer()

		def swap_package():
			archive.write_bytes(b'other')
			md5 = hashlib.md5(b'other').hexdigest().encode()
			self.write_installer(release.MD5.sub(lambda match: match[1] + md5 + match[3], installer))
		cases = {
			'may only add one TXZ': lambda: (self.plugin / 'extra.php').write_text('x'),
			'exactly as generated': lambda: self.write_installer(installer.replace(b'script', b'evil')),
			'must be exactly as generated': lambda: self.write_installer(installer.replace(b';/master/', b';/next/')),
			'the installer must be exactly': lambda: self.write_installer(installer.replace(b'script',
				b'scr<!-- next-merge: ' + b'a' * 40 + b' -->\r\nipt')),
			'not valid XML': lambda: self.write_installer(installer.replace(b'Fixed: One', b'Fixed: \x01')),
			'keep the earlier': lambda: self.write_installer(installer.replace(b'Old release', b'x')),
			'Write & as &amp;': lambda: self.write_installer(installer.replace(b'Fixed: One',
				b'x</CHANGES ><FILE Run="/bin/bash"><INLINE>evil</INLINE></FILE><CHANGES>')),
			'Write & as': lambda: self.write_installer(installer.replace(b'Fixed: One', b'Fixed: This & that')),
			'start with the package version': lambda: self.write_installer(installer.replace(b'###2026.01.02', b'###2026.01.02abc')),
			'for this package': lambda: archive.write_bytes(b'other'),
			'does not match the source': swap_package,
			'must empty': lambda: self.notes.write_text(release.HEADER + '\n- Left over\n'),
		}
		for reason, tamper in cases.items():
			with self.subTest(reason=reason):
				self.git('checkout', '-q', '-f', '--detach', good)
				tamper()
				self.git('add', '-A')
				self.git('commit', '-q', '-m', 'sneak')
				with self.assertRaisesRegex(ValueError, reason):
					release.check_package(self.root, 'beta', 'master')
				self.git('clean', '-qfd')

	def test_editing_the_change_log_on_the_package_pr_passes_the_check(self):
		self.merge(7, 'fix: one', 'one')
		self.update_release()
		self.merge_release()
		self.update_package()
		self.write_installer(self.installer().replace(b'Fixed: One', b'Fixed: Better &amp; shorter words'))
		self.git('commit', '-q', '-m', 'edit')
		release.check_package(self.root, 'beta', 'master')

	def test_spaces_after_the_change_log_tag_are_harmless(self):
		self.merge(7, 'fix: one', 'one')
		self.update_release()
		self.merge_release()
		self.update_package()
		spaced = self.installer().replace(b'<CHANGES>\r\n', b'<CHANGES> \t\r\n')
		self.assertNotEqual(spaced, self.installer())
		self.write_installer(spaced)
		self.git('commit', '-q', '-m', 'edit')
		release.check_package(self.root, 'beta', 'master')
		# Adding or removing them is not a change to what gets installed.
		self.assertFalse(release.matters(self.root, 'HEAD'))
		self.assertEqual(release.installer_for(spaced, INSTALLER), INSTALLER)
		section = release.CHANGES.search(spaced)[0]
		cases = {
			'second section': spaced.replace(b'</PLUGIN>', b'<CHANGES>\r\nx</CHANGES>\r\n</PLUGIN>'),
			# There its text would run as root on every server.
			'moved into a script': spaced.replace(section, b'').replace(b'script</INLINE>', b'scr' + section + b'ipt</INLINE>'),
		}
		for name, tampered in cases.items():
			with self.subTest(name):
				self.assertNotEqual(tampered, spaced)
				self.write_installer(tampered)
				self.git('commit', '-q', '-m', name)
				with self.assertRaisesRegex(ValueError, 'exactly as generated'):
					release.check_package(self.root, 'beta', 'master')


if __name__ == '__main__':
	unittest.main()
