import hashlib
import importlib.util
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

REPO = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('ca_md5', REPO / 'scripts/update-ca-md5.py')
ca_md5 = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ca_md5)


def git(cwd, *args, check=True):
    return subprocess.run(['git', '-C', str(cwd), *args], check=check, text=True, capture_output=True)


class ManifestTests(unittest.TestCase):
    def test_changes_additions_removals_and_idempotence(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            (root / 'a file.txt').write_bytes(b'first\x00\xff')
            (root / 'z').mkdir()
            (root / 'z/data').write_text('last')
            (root / 'ca.md5').write_text('stale self hash')
            (root / '.DS_Store').write_text('ignored')
            (root / '._junk').write_text('ignored')
            (root / 'sftp-config.json').write_text('ignored')
            (root / '.claude').mkdir()
            (root / '.claude/local').write_text('ignored')
            (root / 'link').symlink_to(root / 'a file.txt')
            self.assertTrue(ca_md5.update(root))
            expected = hashlib.md5(b'first\x00\xff').hexdigest() + '  ./a file.txt\n' + hashlib.md5(b'last').hexdigest() + '  ./z/data\n'
            self.assertEqual((root / 'ca.md5').read_text(), expected)
            stamp = (root / 'ca.md5').stat().st_mtime_ns
            self.assertFalse(ca_md5.update(root))
            self.assertEqual((root / 'ca.md5').stat().st_mtime_ns, stamp)
            (root / 'a file.txt').write_text('changed')
            (root / 'z/data').unlink()
            (root / 'new').write_text('added')
            with self.assertRaisesRegex(ValueError, 'does not match'):
                ca_md5.update(root, check=True)
            self.assertEqual((root / 'ca.md5').read_text(), expected)
            ca_md5.update(root)
            text = (root / 'ca.md5').read_text()
            self.assertNotIn('./z/data', text)
            self.assertIn(hashlib.md5(b'changed').hexdigest() + '  ./a file.txt', text)
            self.assertIn(hashlib.md5(b'added').hexdigest() + '  ./new', text)

    def test_gnu_filename_escaping(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            for name in ['line\nbreak', 'back\\slash']:
                (root / name).write_text('data')
            ca_md5.update(root)
            text = (root / 'ca.md5').read_text()
            digest = hashlib.md5(b'data').hexdigest()
            self.assertEqual(text, f'\\{digest}  ./back\\\\slash\n\\{digest}  ./line\\nbreak\n')
            validator = os.environ.get('CA_MD5SUM', 'md5sum')
            if shutil.which(validator):
                result = subprocess.run([validator, '-c', 'ca.md5'], cwd=root, text=True, capture_output=True)
                version = subprocess.run([validator, '--version'], text=True, capture_output=True).stdout
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr + version)

    def test_missing_or_empty_payload_fails(self):
        with tempfile.TemporaryDirectory() as folder:
            with self.assertRaises(ValueError):
                ca_md5.update(Path(folder) / 'missing')
            with self.assertRaises(ValueError):
                ca_md5.update(Path(folder))

    def test_publisher_changes_only_manifest_and_repeated_run_is_noop(self):
        with tempfile.TemporaryDirectory() as folder:
            remote, repo = Path(folder) / 'origin.git', Path(folder) / 'work'
            git(folder, 'init', '--bare', str(remote))
            git(folder, 'clone', str(remote), str(repo))
            git(repo, 'checkout', '-b', 'next')
            git(repo, 'config', 'user.name', 'Test')
            git(repo, 'config', 'user.email', 'test@example.invalid')
            payload = repo / ca_md5.PAYLOAD
            payload.mkdir(parents=True)
            (payload / 'file').write_text('payload')
            (repo / 'scripts').mkdir()
            shutil.copyfile(REPO / 'scripts/update-ca-md5.py', repo / 'scripts/update-ca-md5.py')
            (repo / 'unrelated').write_text('original')
            git(repo, 'add', '.')
            git(repo, 'commit', '-m', 'fixture')
            git(repo, 'push', '-u', 'origin', 'next')
            base = git(repo, 'rev-parse', 'HEAD').stdout.strip()
            (repo / 'unrelated').write_text('staged human edit')
            git(repo, 'add', 'unrelated')
            subprocess.run(['bash', str(REPO / 'scripts/refresh-ca-md5.sh')], cwd=repo, check=True, capture_output=True)
            head = git(repo, 'rev-parse', 'HEAD').stdout.strip()
            self.assertEqual(git(repo, 'diff-tree', '--no-commit-id', '--name-only', '-r', 'HEAD').stdout.strip(), str(ca_md5.PAYLOAD / 'ca.md5'))
            self.assertEqual(git(repo, 'diff', '--cached', '--name-only').stdout.strip(), 'unrelated')
            self.assertEqual(git(remote, 'rev-parse', 'refs/heads/next').stdout.strip(), base)
            subprocess.run(['bash', str(REPO / 'scripts/refresh-ca-md5.sh')], cwd=repo, check=True, capture_output=True)
            self.assertEqual(git(repo, 'rev-parse', 'HEAD').stdout.strip(), head)
