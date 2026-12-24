from datetime import date
from pathlib import Path
import hashlib
import importlib.util
import re
import shutil
import subprocess
import tempfile
import unittest
import xml.etree.ElementTree as ElementTree

REPO = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('beta_plugin', REPO / 'scripts/update-beta-plugin.py')
beta = importlib.util.module_from_spec(spec)
spec.loader.exec_module(beta)
SCRIPTS = ['build-next-archive.py', 'create-reproducible-tar.py', 'update-ca-md5.py']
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
</PLUGIN>
'''


class BetaPluginTests(unittest.TestCase):
	def setUp(self):
		temporary = tempfile.TemporaryDirectory()
		self.addCleanup(temporary.cleanup)
		self.root = Path(temporary.name).resolve()
		self.git('init', '-q', '-b', 'master')
		self.git('config', 'user.name', 'Test')
		self.git('config', 'user.email', 'test@example.invalid')
		self.git('config', 'core.autocrlf', 'false')
		self.git('config', 'commit.gpgsign', 'false')
		self.plugin = self.root / beta.archive_builder.SOURCE / beta.archive_builder.PLUGIN
		for folder in (self.root / 'scripts', self.root / 'archive', self.root / 'plugins', self.plugin):
			folder.mkdir(parents=True)
		for name in SCRIPTS:
			shutil.copyfile(REPO / 'scripts' / name, self.root / 'scripts' / name)
		(self.root / 'archive/keep').touch()
		(self.plugin / 'Apps.page').write_text('start\n')
		(self.root / beta.INSTALLER).write_bytes(INSTALLER.replace('\n', '\r\n').encode())
		self.commit('base')
		self.git('checkout', '-q', '-b', 'beta')

	def git(self, *args):
		return subprocess.check_output(['git', '-C', str(self.root), *args], text=True, stderr=subprocess.DEVNULL).strip()

	def commit(self, message):
		self.git('add', '-A')
		self.git('commit', '-q', '-m', message)

	def merge(self, number, title, source=None, branch=None):
		branch = branch or f'topic/{number}'
		self.git('checkout', '-q', '-b', branch)
		if source:
			(self.plugin / 'Apps.page').write_text(source)
			self.git('add', '-A')
		self.git('commit', '-q', '--allow-empty', '-m', 'work')
		self.git('checkout', '-q', 'beta')
		self.git('merge', '-q', '--no-ff', '-m', f'Merge pull request #{number} from unraid/{branch}', '-m', title, branch)

	def package(self, day=2, **options):
		head = self.git('rev-parse', 'HEAD')
		subprocess.run(['python3', 'scripts/update-ca-md5.py'], cwd=self.root, check=True, stdout=subprocess.DEVNULL)
		self.git('add', '-A')
		self.git('commit', '-q', '--allow-empty', '-m', 'checksums')
		options = {'others': (), 'waiting': 'none', **options}
		return beta.update(self.root, head, 'master', build_day=date(2026, 1, day), **options)

	def text(self):
		return (self.root / beta.INSTALLER).read_bytes().decode().replace('\r\n', '\n')

	def entries(self):
		return re.findall(r'^(?:###|- ).*$', self.text().split('<CHANGES>')[1].split('</CHANGES>')[0], re.M)

	def test_writes_a_dated_plain_english_entry(self):
		self.merge(7, 'fix(apps): see [the guide](https://example.com/x) for `a & b` <c> (#6)', 'one')
		self.merge(8, 'feat(apps): show badges (beta)', 'two')
		self.merge(9, 'ci: tooling only')
		archive = self.package()
		self.assertEqual(archive.name, 'community.applications-2026.01.02-x86_64-1.txz')
		raw = (self.root / beta.INSTALLER).read_bytes()
		self.assertEqual(raw.count(b'\n'), raw.count(b'\r\n'))
		self.assertIn(hashlib.md5(archive.read_bytes()).hexdigest(), self.text())
		self.assertEqual(self.entries(), ['###2026.01.02',
			'- Fixed: See the guide for a &amp;amp; b &amp;lt;c&amp;gt;', '- Added: Show badges',
			'###2026.01.01', '- Changed: Old release'])
		changes = ElementTree.fromstring(self.text()).find('CHANGES').text
		self.assertIn('a &amp; b &lt;c&gt;', changes)

	def test_no_package_without_a_payload_change(self):
		self.merge(7, 'fix: one', 'one')
		self.assertIsNotNone(self.package())
		self.commit('package')
		self.merge(8, 'docs: readme only')
		self.assertIsNone(self.package(day=5))

	def test_next_package_keeps_edits_and_moves_to_the_new_date(self):
		self.merge(7, 'fix: one', 'one')
		self.package()
		path = self.root / beta.INSTALLER
		path.write_bytes(path.read_bytes().replace(b'Fixed: One', b'Fixed: Better words'))
		self.commit('package')
		self.merge(8, 'fix: two', 'two')
		self.package(day=3)
		self.assertEqual(self.entries()[:4], ['###2026.01.03', '- Fixed: Better words', '- Fixed: Two', '###2026.01.01'])

	def test_released_entry_is_left_alone(self):
		self.merge(7, 'fix: one', 'one')
		self.package()
		self.commit('package')
		self.git('checkout', '-q', 'master')
		self.git('merge', '-q', '--no-ff', '-m', 'release', 'beta')
		self.git('checkout', '-q', 'beta')
		self.merge(8, 'fix: two', 'two')
		self.package(day=3)
		self.assertEqual(self.entries()[:4], ['###2026.01.03', '- Fixed: Two', '###2026.01.02', '- Fixed: One'])

	def test_promotion_from_next_lists_its_pull_requests_and_restores_master_urls(self):
		self.git('checkout', '-q', '-b', 'next')
		(self.plugin / 'Apps.page').write_text('from next')
		path = self.root / beta.INSTALLER
		path.write_bytes(path.read_bytes().replace(b';/master/', b';/next/'))
		self.commit('feat: squashed change (#20)')
		self.git('checkout', '-q', 'beta')
		self.git('merge', '-q', '--no-ff', '-m', 'Merge pull request #21 from unraid/next', '-m', 'chore: promote next to beta', 'next')
		self.package()
		self.assertEqual(self.entries()[1:3], ['- Added: Squashed change', '###2026.01.01'])
		self.assertNotIn('/next/', self.text())
		self.assertEqual(self.text().count(';/master/'), 2)

	def test_skips_a_name_already_used_by_next(self):
		self.git('checkout', '-q', '-b', 'next')
		(self.root / 'archive/community.applications-2026.01.02-x86_64-1.txz').write_bytes(b'x')
		self.commit('next package')
		self.git('checkout', '-q', 'beta')
		self.merge(7, 'fix: one', 'one')
		archive = self.package(others=('next', 'missing'))
		self.assertEqual(archive.name, 'community.applications-2026.01.02a-x86_64-1.txz')
		self.assertIn('"2026.01.02a"', self.text())

	def test_squash_at_the_head_without_a_body(self):
		(self.plugin / 'Apps.page').write_text('one')
		self.commit('fix(apps): stop a crash (#300)')
		self.package()
		self.assertEqual(self.entries()[1:3], ['- Fixed: Stop a crash', '###2026.01.01'])

	def test_rebased_commits_are_listed_but_not_a_pull_requests_own_commits(self):
		(self.plugin / 'Apps.page').write_text('one')
		self.commit('fix(apps): rebased change')
		self.merge(7, 'feat: merged change', 'two')
		self.package()
		self.assertEqual(self.entries()[1:4], ['- Fixed: Rebased change', '- Added: Merged change', '###2026.01.01'])

	def test_package_already_built_on_next_gets_an_entry_and_master_urls(self):
		self.git('checkout', '-q', '-b', 'next')
		(self.plugin / 'Apps.page').write_text('from next')
		self.commit('feat: from next (#20)')
		archive = self.package()
		text = INSTALLER.replace(';/master/', ';/next/').replace('0' * 32, hashlib.md5(archive.read_bytes()).hexdigest())
		text = text.replace('version   "2026.01.01"', 'version   "2026.01.02"')
		(self.root / beta.INSTALLER).write_bytes(text.replace('\n', '\r\n').encode())
		self.commit('chore: package next')
		self.git('checkout', '-q', 'beta')
		self.git('merge', '-q', '--no-ff', '-m', 'Merge pull request #21 from unraid/next', '-m', 'chore: promote', 'next')
		self.assertEqual(self.package(day=9), archive)
		self.assertEqual(self.entries()[:3], ['###2026.01.02', '- Added: From next', '###2026.01.01'])
		self.assertNotIn('/next/', self.text())

	def test_rebased_beta_change_survives_a_round_trip_through_next(self):
		self.git('branch', 'next')
		(self.plugin / 'Apps.page').write_text('one')
		self.commit('fix(apps): rebased beta fix')
		self.git('checkout', '-q', 'next')
		self.git('merge', '-q', '--no-ff', '-m', 'Merge pull request #310 from unraid/sync/beta', '-m', 'chore: sync', 'beta')
		self.git('checkout', '-q', 'beta')
		self.git('merge', '-q', '--no-ff', '-m', 'Merge pull request #311 from unraid/next', '-m', 'chore: promote', 'next')
		self.package()
		self.assertIn('- Fixed: Rebased beta fix', self.entries())

	def test_edits_on_the_open_package_pr_survive_later_merges(self):
		self.merge(7, 'fix: one', 'one')
		self.merge(8, 'fix: one again', 'two')
		self.git('checkout', '-q', '-b', 'waiting')
		self.package()
		path = self.root / beta.INSTALLER
		path.write_bytes(path.read_bytes().replace(b'- Fixed: One\r\n- Fixed: One again', b'- Fixed: Concise\r\n  second line'))
		self.commit('package and edits')
		self.git('checkout', '-q', 'beta')
		self.merge(9, 'feat: two', 'three')
		self.package(day=3, waiting='waiting')
		self.assertIn('<CHANGES>\n###2026.01.03\n- Fixed: Concise\n  second line\n- Added: Two\n\n###2026.01.01\n', self.text())

	def test_a_leftover_package_branch_does_not_undo_edits_on_beta(self):
		self.merge(7, 'fix: one', 'one')
		self.package()
		self.commit('package')
		self.git('branch', 'waiting')
		path = self.root / beta.INSTALLER
		path.write_bytes(path.read_bytes().replace(b'Fixed: One', b'Fixed: Better'))
		self.commit('edit')
		self.merge(8, 'fix: two', 'two')
		self.package(day=3, waiting='waiting')
		self.assertEqual(self.entries()[:4], ['###2026.01.03', '- Fixed: Better', '- Fixed: Two', '###2026.01.01'])

	def edit(self, old, new):
		path = self.root / beta.INSTALLER
		self.assertIn(old.encode(), path.read_bytes())
		path.write_bytes(path.read_bytes().replace(old.encode(), new.encode()))

	def packaged_then_waiting(self):
		self.merge(7, 'fix: one', 'one')
		self.package()
		self.commit('package')
		self.merge(8, 'fix: two', 'two')
		self.git('checkout', '-q', '-b', 'waiting')
		self.package(day=3)
		self.commit('newer package')
		self.git('checkout', '-q', 'beta')

	def test_edits_on_beta_win_while_a_newer_package_waits(self):
		self.packaged_then_waiting()
		self.edit('Fixed: One', 'Fixed: Owner edit')
		self.commit('edit on beta')
		self.package(day=4, waiting='waiting')
		self.assertEqual(self.entries()[:4], ['###2026.01.04', '- Fixed: Owner edit', '- Fixed: Two', '###2026.01.01'])

	def test_release_while_a_package_waits_does_not_repeat_lines(self):
		self.packaged_then_waiting()
		self.git('checkout', '-q', 'master')
		self.git('merge', '-q', '--no-ff', '-m', 'release', 'beta')
		self.git('checkout', '-q', 'beta')
		self.merge(9, 'fix: three', 'three')
		self.package(day=4, waiting='waiting')
		self.assertEqual(self.entries()[:5],
			['###2026.01.04', '- Fixed: Two', '- Fixed: Three', '###2026.01.02', '- Fixed: One'])


if __name__ == '__main__':
	unittest.main()
