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
		self.notes = self.root / beta.NOTES
		self.notes.write_text('## Unreleased\n\n- Added: Shipped long ago\n')
		self.commit('base')
		self.git('checkout', '-q', '-b', 'beta')

	def git(self, *args):
		return subprocess.check_output(['git', '-C', str(self.root), *args], text=True, stderr=subprocess.DEVNULL).strip()

	def commit(self, message):
		self.git('add', '-A')
		self.git('commit', '-q', '-m', message)

	def merge(self, number, title, source=None, notes=None, branch=None):
		branch = branch or f'topic/{number}'
		self.git('checkout', '-q', '-b', branch)
		if source:
			(self.plugin / 'Apps.page').write_text(source)
		if notes is not None:
			self.notes.write_text(notes)
		self.git('add', '-A')
		self.git('commit', '-q', '--allow-empty', '-m', 'work')
		self.git('checkout', '-q', 'beta')
		self.git('merge', '-q', '--no-ff', '-m', f'Merge pull request #{number} from unraid/{branch}', '-m', title, branch)

	def package(self, day=2, **options):
		head = self.git('rev-parse', 'HEAD')
		subprocess.run(['python3', 'scripts/update-ca-md5.py'], cwd=self.root, check=True, stdout=subprocess.DEVNULL)
		self.git('add', '-A')
		self.git('commit', '-q', '--allow-empty', '-m', 'checksums')
		options.setdefault('others', ())
		return beta.update(self.root, head, 'master', build_day=date(2026, 1, day), **options)

	def text(self):
		return (self.root / beta.INSTALLER).read_bytes().decode().replace('\r\n', '\n')

	def entries(self):
		return re.findall(r'^(?:###|- ).*$', self.text().split('<CHANGES>')[1].split('</CHANGES>')[0], re.M)

	def test_writes_a_dated_plain_english_entry(self):
		notes = self.notes.read_text() + '- Fixed: See [the guide](https://example.com/x) for `a & b` <c> (#7)\n'
		self.merge(7, 'fix(apps): internal title', 'one', notes)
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

	def test_later_note_rewords_an_earlier_pull_request(self):
		self.merge(7, 'perf: compute bound once', 'one')
		self.merge(8, 'docs: wording', notes='- Changed: Faster searches (#7)\n')
		self.package()
		self.assertEqual(self.entries()[1:3], ['- Changed: Faster searches', '###2026.01.01'])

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


if __name__ == '__main__':
	unittest.main()
