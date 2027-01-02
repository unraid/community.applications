#!/usr/bin/env python3
"""Before 7.2 Unraid has no Smoothie Charts, so the installer adds it from its own package.

After a change in source/ca.smoothie, build it again under a new version or build number, and
put its name and MD5 in the installer:
python3 scripts/create-reproducible-tar.py source/ca.smoothie packages/ca.smoothie-1.37-noarch-2.txz 1798675200
"""
from pathlib import Path
import hashlib
import importlib.util
import tarfile
import xml.etree.ElementTree as ET

import chatty

ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / 'source/ca.smoothie'
INSTALLER = ROOT / 'plugins/community.applications.plg'
# Installers that are already on servers still download these, so they stay as they are.
PUBLISHED = {
	'ca.smoothie-1.37-noarch-1.txz': 'b9d5d7c6dc309c9b97742a475c2c801a',
}

spec = importlib.util.spec_from_file_location('release', ROOT / 'scripts/release.py')
release = importlib.util.module_from_spec(spec)
spec.loader.exec_module(release)


def files(installer):
	return ET.fromstring(installer).findall('FILE')


def smoothie(installer):
	found = [file for file in files(installer) if 'ca.smoothie' in file.get('Name', '')]
	assert len(found) == 1, 'the installer adds Smoothie once'
	return found[0]


class SmoothiePackage(chatty.TestCase):
	def setUp(self):
		self.installer = INSTALLER.read_bytes()
		self.file = smoothie(self.installer)
		self.package = ROOT / 'packages' / Path(self.file.get('Name')).name

	def test_checksum(self):
		self.assertEqual(self.file.findtext('MD5'), hashlib.md5(self.package.read_bytes()).hexdigest())

	def test_published_packages_stay(self):
		for name, checksum in PUBLISHED.items():
			self.assertEqual(hashlib.md5((ROOT / 'packages' / name).read_bytes()).hexdigest(), checksum, name)

	def test_package_holds_the_source(self):
		with tarfile.open(self.package) as tar:
			packed = {member.name.removeprefix('./'): tar.extractfile(member).read() for member in tar if member.isfile()}
			self.assertEqual({(member.uid, member.gid, member.mode) for member in tar}, {(0, 0, 0o755)})
		source = {path.relative_to(SOURCE).as_posix(): path.read_bytes()
			for path in SOURCE.rglob('*') if path.is_file() and path.name != '.DS_Store'}
		self.assertEqual(packed, source)

	def test_stays_out_of_the_ca_folder(self):
		# Otherwise copying the CA folder from a server would add Smoothie to CA's own code.
		with tarfile.open(self.package) as tar:
			for member in tar:
				if member.isfile():
					self.assertTrue(member.name.startswith('./usr/local/emhttp/plugins/community.applications.smoothie/'), member.name)

	def test_versions_match_the_page(self):
		# Max includes the version itself, and the page looks for anything after it.
		limit = self.file.get('Max')
		page = (ROOT / release.PAYLOAD / 'Apps.page').read_text()
		self.assertIn(f"""$responsiveOS = version_compare($GLOBALS['caSettings']['unRaidVersion'],"{limit}",">");""", page)

	def test_installed_after_ca(self):
		names = [file.get('Name', '') for file in files(self.installer)]
		main = next(i for i, name in enumerate(names) if '/community.applications-' in name)
		self.assertGreater(names.index(self.file.get('Name')), main)
		# The installer deletes older packages of CA by this name.
		self.assertFalse(self.package.name.startswith('community.applications'))

	def test_release_downloads_it_from_master(self):
		released = smoothie(release.installer_for(self.installer, self.installer))
		self.assertEqual(released.findtext('URL'),
			f'https://raw.githubusercontent.com/unraid/community.applications/master/packages/{self.package.name}')
		# A release keeps only the packages in archive that master already has.
		self.assertNotIn('/archive/', released.findtext('URL'))

	def test_removed_with_ca(self):
		remove = next(file for file in files(self.installer) if file.get('Method') == 'remove')
		self.assertIn(f'removepkg {self.package.stem};', remove.findtext('INLINE'))
