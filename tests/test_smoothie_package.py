#!/usr/bin/env python3
"""Before 7.2 Unraid has no Smoothie Charts, so the installer adds it from its own package.

After a change in source/ca.smoothie, build it again under a new version or build number, and
put its name and MD5 in the installer:
python3 scripts/create-reproducible-tar.py source/ca.smoothie packages/ca.smoothie-1.37-noarch-1.txz 1798675200
"""
from pathlib import Path
import hashlib
import importlib.util
import os
import re
import subprocess
import tarfile
import tempfile
import xml.etree.ElementTree as ET

import chatty

ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / 'source/ca.smoothie'
INSTALLER = ROOT / 'plugins/community.applications.plg'

spec = importlib.util.spec_from_file_location('release', ROOT / 'scripts/release.py')
release = importlib.util.module_from_spec(spec)
spec.loader.exec_module(release)


def files(installer):
	return ET.fromstring(installer).findall('FILE')


def smoothie(installer):
	found = [file for file in files(installer) if file.get('Method') is None and 'ca.smoothie' in (file.findtext('INLINE') or '')]
	assert len(found) == 1, 'the installer adds Smoothie once'
	return found[0]


class SmoothiePackage(chatty.TestCase):
	def setUp(self):
		self.installer = INSTALLER.read_bytes()
		self.file = smoothie(self.installer)
		self.script = self.file.findtext('INLINE')
		self.package = ROOT / 'packages' / re.search(r'/packages/([^/"]+)"', self.script)[1]

	def install(self, folder, downloads):
		"""Run the installer's script with its programs replaced. Return the exit code and the commands it ran."""
		commands = Path(folder) / 'commands'
		commands.write_text('')
		stubs = {
			'wget': f'cp "{self.package}" "${{@: -2:1}}"' if downloads else 'exit 4',
			'upgradepkg': 'true',
		}
		for name, body in stubs.items():
			stub = Path(folder) / name
			stub.write_text(f'#!/bin/bash\necho {name} >> "{commands}"\n{body}\n')
			stub.chmod(0o755)
		script = self.script.replace('/boot/config/plugins/community.applications', folder)
		result = subprocess.run(['bash', '-c', script], env={**os.environ, 'PATH': f"{folder}:{os.environ['PATH']}"}, capture_output=True, text=True)
		return result.returncode, commands.read_text().split(), result.stdout

	def test_a_failed_download_does_not_stop_the_installer(self):
		with tempfile.TemporaryDirectory() as folder:
			code, commands, output = self.install(folder, downloads=False)
			self.assertEqual((code, commands), (0, ['wget']))
			self.assertIn('Could not download Smoothie Charts', output)
			self.assertFalse((Path(folder) / self.package.name).exists(), 'nothing incomplete stays on the flash drive')

	def test_downloaded_once(self):
		with tempfile.TemporaryDirectory() as folder:
			self.assertEqual(self.install(folder, downloads=True)[:2], (0, ['wget', 'upgradepkg']))
			self.assertEqual(self.install(folder, downloads=False)[:2], (0, ['upgradepkg']), 'the next start needs no network')
			(Path(folder) / self.package.name).write_text('damaged')
			self.assertEqual(self.install(folder, downloads=True)[:2], (0, ['wget', 'upgradepkg']), 'a damaged file is downloaded again')

	def test_checksum(self):
		self.assertIn(hashlib.md5(self.package.read_bytes()).hexdigest(), self.script)

	def test_package_holds_the_source(self):
		with tarfile.open(self.package) as tar:
			packed = {member.name.removeprefix('./'): tar.extractfile(member).read() for member in tar if member.isfile()}
			self.assertEqual({(member.uid, member.gid, member.mode) for member in tar}, {(0, 0, 0o755)})
		source = {path.relative_to(SOURCE).as_posix(): path.read_bytes()
			for path in SOURCE.rglob('*') if path.is_file() and path.name != '.DS_Store'}
		self.assertEqual(packed, source)

	def test_versions_match_the_page(self):
		# Max includes the version itself, and the page looks for anything after it.
		limit = self.file.get('Max')
		page = (ROOT / release.PAYLOAD / 'Apps.page').read_text()
		self.assertIn(f"""$responsiveOS = version_compare($GLOBALS['caSettings']['unRaidVersion'],"{limit}",">");""", page)

	def test_installed_after_ca(self):
		order = [ET.tostring(file) for file in files(self.installer)]
		main = next(i for i, file in enumerate(files(self.installer)) if '/community.applications-' in file.get('Name', ''))
		self.assertGreater(order.index(ET.tostring(self.file)), main)
		# The installer deletes older packages of CA by this name.
		self.assertFalse(self.package.name.startswith('community.applications'))

	def test_release_downloads_it_from_master(self):
		released = smoothie(release.installer_for(self.installer, self.installer))
		# Not from archive, where a release keeps only the packages that master already has.
		self.assertIn(f'"https://raw.githubusercontent.com/unraid/community.applications/master/packages/{self.package.name}"', released.findtext('INLINE'))

	def test_removed_with_ca(self):
		remove = next(file for file in files(self.installer) if file.get('Method') == 'remove')
		self.assertIn(f'removepkg {self.package.stem};', remove.findtext('INLINE'))
