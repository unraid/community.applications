"""The generated package publisher must never push unchecked files to next."""
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

import chatty

REPO = Path(__file__).resolve().parents[1]
PAYLOAD = Path('source/community.applications/usr/local/emhttp/plugins/community.applications')


def git(root, *args):
    return subprocess.check_output(['git', '-C', str(root), *args], text=True, stderr=subprocess.DEVNULL).strip()


class PackagePullRequestTests(chatty.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.remote = self.root / 'origin.git'
        self.work = self.root / 'work'
        git(self.root, 'init', '--bare', str(self.remote))
        git(self.root, 'clone', str(self.remote), str(self.work))
        git(self.work, 'checkout', '-b', 'next')
        git(self.work, 'config', 'user.name', 'Test')
        git(self.work, 'config', 'user.email', 'test@example.invalid')
        (self.work / PAYLOAD).mkdir(parents=True)
        (self.work / PAYLOAD / 'Apps.page').write_text('source')
        (self.work / 'plugins').mkdir()
        (self.work / 'plugins/community.applications.plg').write_text('old installer')
        (self.work / 'scripts').mkdir()
        shutil.copyfile(REPO / 'scripts/update-ca-md5.py', self.work / 'scripts/update-ca-md5.py')
        subprocess.run(['python3', 'scripts/update-ca-md5.py'], cwd=self.work, check=True, capture_output=True)
        git(self.work, 'add', '.')
        git(self.work, 'commit', '-m', 'next source')
        self.base = git(self.work, 'rev-parse', 'HEAD')
        git(self.work, 'push', '-u', 'origin', 'next')
        mock_bin = self.root / 'bin'
        mock_bin.mkdir()
        gh = mock_bin / 'gh'
        gh.write_text('''#!/bin/sh
printf '%s\\n' "$*" >> "$GH_LOG"
if [ "$1" = pr ] && [ "$2" = list ]; then
  printf '%s' "${MOCK_PR_NUMBER:-}"
elif [ "$1" = pr ] && [ "$2" = create ]; then
  while [ "$1" != --body-file ]; do shift; done
  cp "$2" "$PR_BODY"
  echo 'https://github.com/unraid/community.applications/pull/999'
elif [ "$1" = api ] && [ "$2" = --method ]; then
  for arg in "$@"; do case "$arg" in body=@*) cp "${arg#body=@}" "$PR_BODY";; esac; done
elif [ "$1" = api ]; then
  cat "$PR_BODY"
else
  exit 1
fi
''')
        gh.chmod(0o755)
        self.log = self.root / 'gh.log'
        self.body = self.root / 'body.md'
        self.prs = self.root / 'prs.md'
        self.list_prs(1)
        self.env = dict(os.environ, PATH=f'{mock_bin}:{os.environ["PATH"]}',
                        GH_LOG=str(self.log), PR_BODY=str(self.body), CA_NEXT_PRS_FILE=str(self.prs),
                        GITHUB_REPOSITORY='unraid/community.applications',
                        CA_NEXT_MERGE_SHA=self.base, CA_NEXT_BASE_SHA=self.base)

    def list_prs(self, *numbers):
        self.prs.write_text('\n'.join(['<!-- ca-next-package:start -->', *(f'- #{n}' for n in numbers),
                                       '<!-- ca-next-package:end -->']))

    def generate(self, version):
        (self.work / 'archive').mkdir(exist_ok=True)
        archive = self.work / 'archive' / f'community.applications-next-2026.12.16{version}-x86_64-1.txz'
        archive.write_bytes(version.encode() or b'package')
        (self.work / 'plugins/community.applications.plg').write_text(f'installer {version}')
        git(self.work, 'add', '.')
        git(self.work, 'commit', '-m', 'generated package')

    def publish(self, **extra_env):
        return subprocess.run(['bash', str(REPO / 'scripts/open-next-package-pr.sh')],
                              cwd=self.work, env=dict(self.env, **extra_env),
                              text=True, capture_output=True)

    def test_creates_and_updates_checked_package_pr_without_pushing_next(self):
        self.generate('')
        first = self.publish()
        self.assertEqual(first.returncode, 0, first.stdout + first.stderr)
        self.assertEqual(git(self.remote, 'rev-parse', 'refs/heads/next'), self.base)
        self.assertEqual(git(self.remote, 'rev-parse', 'refs/heads/automation/next-package'),
                         git(self.work, 'rev-parse', 'HEAD'))
        self.assertIn('pr create ', self.log.read_text())

        self.assertIn(self.prs.read_text(), self.body.read_text())
        self.body.write_text(self.body.read_text() + '\nMaintainer note.\n')
        self.list_prs(1, 2)

        # A later source merge replaces the bot branch; the first package PR stays open.
        git(self.work, 'reset', '--hard', self.base)
        (self.work / PAYLOAD / 'Apps.page').write_text('new source')
        git(self.work, 'add', '.')
        git(self.work, 'commit', '-m', 'second source merge')
        second_base = git(self.work, 'rev-parse', 'HEAD')
        git(self.work, 'push', 'origin', 'HEAD:refs/heads/next')
        subprocess.run(['python3', 'scripts/update-ca-md5.py'], cwd=self.work, check=True, capture_output=True)
        git(self.work, 'add', str(PAYLOAD / 'ca.md5'))
        git(self.work, 'commit', '-m', 'refresh checksum')
        self.generate('a')
        second = self.publish(CA_NEXT_MERGE_SHA=second_base, CA_NEXT_BASE_SHA=second_base,
                              MOCK_PR_NUMBER='42')
        self.assertEqual(second.returncode, 0, second.stdout + second.stderr)
        self.assertEqual(git(self.remote, 'rev-parse', 'refs/heads/next'), second_base)
        self.assertEqual(git(self.remote, 'rev-parse', 'refs/heads/automation/next-package'),
                         git(self.work, 'rev-parse', 'HEAD'))
        self.assertEqual(self.log.read_text().count('pr create '), 1)
        body = self.body.read_text()
        self.assertIn(self.prs.read_text(), body)
        self.assertEqual(body.count('ca-next-package:start'), 1)
        self.assertIn('Maintainer note.', body)
        self.assertIn('## Generated files', body)

    def test_adds_the_list_to_a_description_without_one(self):
        self.generate('')
        self.body.write_text('Older description.\n')
        result = self.publish(MOCK_PR_NUMBER='42')
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(self.body.read_text(), f'Older description.\n\n{self.prs.read_text()}\n')

    def test_publishes_without_a_list_and_keeps_an_existing_one(self):
        listed = self.prs.read_text()
        self.prs.unlink()
        self.generate('')
        created = self.publish()
        self.assertEqual(created.returncode, 0, created.stdout + created.stderr)
        self.assertIn('could not be built', self.body.read_text())
        self.assertIn('::warning::', created.stdout)
        self.assertEqual(self.body.read_text().count('ca-next-package:start'), 1)
        self.body.write_text(listed)
        updated = self.publish(MOCK_PR_NUMBER='42')
        self.assertEqual(updated.returncode, 0, updated.stdout + updated.stderr)
        self.assertEqual(self.body.read_text(), listed)
        self.assertIn('::warning::', updated.stdout)

    def test_never_overwrites_an_edit_made_during_the_run(self):
        self.generate('')
        self.assertEqual(self.publish().returncode, 0)
        editor = self.root / 'editor'
        git(self.root, 'clone', '-b', 'automation/next-package', str(self.remote), str(editor))
        (editor / 'plugins/community.applications.plg').write_text('edited installer')
        git(editor, '-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', 'commit', '-am', 'edit')
        git(editor, 'push', 'origin', 'HEAD')
        edited = git(editor, 'rev-parse', 'HEAD')
        git(self.work, 'reset', '--hard', self.base)
        self.generate('a')
        result = self.publish(MOCK_PR_NUMBER='42')
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('re-run the job', result.stderr)
        self.assertEqual(git(self.remote, 'rev-parse', 'refs/heads/automation/next-package'), edited)

    def test_unchanged_generated_files_are_a_noop(self):
        result = self.publish()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn('no PR needed', result.stdout)
        self.assertEqual(git(self.remote, 'rev-parse', 'refs/heads/next'), self.base)
        self.assertFalse(self.log.exists())

    def test_rejects_unrelated_changes_before_pushing(self):
        self.generate('')
        (self.work / 'unrelated').write_text('must not publish')
        git(self.work, 'add', '.')
        git(self.work, 'commit', '-m', 'unrelated')
        result = self.publish()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('Unexpected package PR file', result.stderr)
        self.assertEqual(git(self.remote, 'rev-parse', 'refs/heads/next'), self.base)
        self.assertNotIn('pr create ', self.log.read_text() if self.log.exists() else '')


if __name__ == '__main__':
    unittest.main()
