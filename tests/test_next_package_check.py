"""A package that does not hold the source it would be merged into must not pass."""
from datetime import date
import shutil
import subprocess

import chatty
import test_next_archive as fixtures
import test_next_plugin

git, REPO = fixtures.git, fixtures.REPO


class PackageCheckTests(chatty.TestCase):
	save_source = fixtures.ArchiveTests.save_source

	def setUp(self):
		fixtures.ArchiveTests.setUp(self)
		shutil.copyfile(REPO / 'scripts/check-next-package.py', self.root / 'scripts/check-next-package.py')
		self.package = test_next_plugin.plugin.update(self.root, git(self.root, 'rev-parse', 'HEAD'), date(2026, 12, 11))
		git(self.root, 'add', '.')
		git(self.root, 'commit', '-m', 'package')

	def check(self):
		return subprocess.run(['python3', 'scripts/check-next-package.py'], cwd=self.root, text=True, capture_output=True)

	def test_a_package_built_from_this_source_passes(self):
		result = self.check()
		self.assertEqual(result.returncode, 0, result.stderr)
		self.assertIn(self.package.name, result.stdout)

	def test_a_merge_that_changes_nothing_in_the_package_passes(self):
		(self.root / 'README.md').write_text('documentation')
		git(self.root, 'add', '.')
		git(self.root, 'commit', '-m', 'docs')
		self.assertEqual(self.check().returncode, 0)

	def test_newer_source_fails(self):
		(self.plugin / 'Apps.page').write_text('newer source')
		git(self.root, 'add', '.')
		git(self.root, 'commit', '-m', 'source merged after the package was built')
		result = self.check()
		self.assertEqual(result.returncode, 1)
		self.assertIn('::error::This package was not built from the newest source', result.stderr)

	def test_newer_source_with_matching_checksums_fails(self):
		(self.plugin / 'Apps.page').write_text('newer source')
		self.save_source()
		result = self.check()
		self.assertEqual(result.returncode, 1)
		self.assertIn('::error::This package was not built from the newest source', result.stderr)

	def test_an_installer_without_its_archive_fails(self):
		self.package.unlink()
		result = self.check()
		self.assertEqual(result.returncode, 1)
		self.assertIn('does not exist', result.stderr)
