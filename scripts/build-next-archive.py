#!/usr/bin/env python3
"""Build an Unraid-compatible next snapshot from the source package contents."""
import argparse
from datetime import datetime, timezone
from pathlib import Path
import shutil
import subprocess
import tempfile

SOURCE = Path('source/community.applications')
PLUGIN = Path('usr/local/emhttp/plugins/community.applications')


def git(root, *args):
    return subprocess.check_output(['git', '-C', str(root), *args], text=True).strip()


def build(root: Path) -> Path:
    root = root.resolve()
    source = root / SOURCE
    if not (source / PLUGIN / 'Apps.page').is_file():
        raise ValueError('Source package is missing the Community Applications payload')
    if git(root, 'status', '--porcelain', '--untracked-files=all', '--', str(SOURCE)):
        raise ValueError('Commit source changes before building a next snapshot')
    revision = git(root, 'log', '-1', '--format=%H', 'HEAD', '--', str(SOURCE))
    if not revision:
        raise ValueError('No committed source revision found')
    timestamp = int(git(root, 'show', '-s', '--format=%ct', revision))
    date = datetime.fromtimestamp(timestamp, timezone.utc).strftime('%Y.%m.%d')
    destination = root / 'archive' / f'community.applications-{date}_next_{revision[:12]}-x86_64-1.txz'
    with tempfile.TemporaryDirectory(prefix='ca-next-archive-') as temporary:
        staging = Path(temporary) / 'payload'
        shutil.copytree(source, staging, symlinks=True,
                        ignore=shutil.ignore_patterns('.DS_Store', '._*', 'sftp-config.json', '.claude'))
        # Do not package stale hashes. Workflow refreshes and commits ca.md5 first.
        subprocess.run(['python3', str(root / 'scripts/update-ca-md5.py'), str(staging / PLUGIN), '--check'],
                       check=True, stdout=subprocess.DEVNULL)
        candidate = Path(temporary) / 'package.txz'
        subprocess.run(['python3', str(root / 'scripts/create-reproducible-tar.py'),
                        str(staging), str(candidate), str(timestamp)], check=True)
        # Rebuilding the same source must be byte-identical, even on a different OS.
        # Do not silently replace an existing archive with different bytes.
        if destination.exists():
            if destination.read_bytes() != candidate.read_bytes():
                raise ValueError(f'Existing snapshot differs from rebuilt source: {destination.name}')
        else:
            destination.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(candidate, destination)
    return destination


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--root', type=Path, default=Path(__file__).resolve().parents[1])
    args = parser.parse_args()
    archive = build(args.root)
    # stdout is a single repo-relative path for the workflow publisher.
    print(archive.relative_to(args.root.resolve()).as_posix())
