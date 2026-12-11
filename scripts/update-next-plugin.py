#!/usr/bin/env python3
"""Build and update the next installer on the next branch."""
from pathlib import Path
import argparse
import hashlib
import importlib.util
import re
import subprocess

spec = importlib.util.spec_from_file_location('next_archive', Path(__file__).with_name('build-next-archive.py'))
archive_builder = importlib.util.module_from_spec(spec)
spec.loader.exec_module(archive_builder)
MANIFEST = Path('plugins/community.applications-next.plg')
MARKER = rb'<!-- next-merge: ([0-9a-f]{40}) -->'


def render(root, archive, merge_sha=None):
    match = re.fullmatch(r'community\.applications-(\d{4}\.\d{2}\.\d{2}[a-z]*)-x86_64-1\.txz', archive.name)
    if not match or archive.parent.resolve() != (root / 'archive').resolve():
        raise ValueError('Expected a dated repository archive')
    data = (root / 'plugins/community.applications.plg').read_bytes()
    data = re.sub(MARKER + rb'\r?\n', b'', data)
    replacements = [
        (rb'(<!ENTITY version\s+")[^"]+(">)', match[1].encode()),
        (rb'(<!ENTITY md5\s+")[^"]+(">)', hashlib.md5(archive.read_bytes()).hexdigest().encode()),
        (rb'(<!ENTITY pluginURL\s+")[^"]+(">)', b'https://raw.githubusercontent.com/&github;/next/plugins/&name;-next.plg'),
    ]
    for pattern, value in replacements:
        data, count = re.subn(pattern, lambda m: m[1] + value + m[2], data)
        if count != 1:
            raise ValueError('Expected exactly one installer entity')
    old = b'https://raw.githubusercontent.com/&github;/master/archive/&name;-&version;-x86_64-1.txz'
    data = data.replace(old.replace(b'/master/', b'/next/'), old)
    if data.count(old) != 1:
        raise ValueError('Expected exactly one source archive URL')
    data = data.replace(old, old.replace(b'/master/', b'/next/'))
    migration = (root / 'scripts/next-plugin-preinstall.php').read_bytes().removeprefix(b'<?php\n')
    newline = b'\r\n' if b'\r\n' in data else b'\n'
    anchor = b'  echo "Cleaning Up Old Versions\\n";'
    if data.count(anchor) != 1:
        raise ValueError('Expected exactly one pre-install cleanup section')
    data = data.replace(anchor, migration.replace(b'\n', newline) + anchor, 1)
    if merge_sha:
        if not re.fullmatch('[0-9a-f]{40}', merge_sha):
            raise ValueError('Expected a full merge commit SHA')
        data = data.replace(b'<PLUGIN ', f'<!-- next-merge: {merge_sha} -->\r\n<PLUGIN '.encode(), 1)
    (root / MANIFEST).write_bytes(data)


def update(root, merge_sha=None, build_day=None):
    previous = root / MANIFEST
    marker = re.search(MARKER, previous.read_bytes()) if previous.exists() else None
    recorded = marker[1].decode() if marker else None
    if merge_sha:
        if not re.fullmatch('[0-9a-f]{40}', merge_sha):
            raise ValueError('Expected a full merge commit SHA')
        archive_builder.git(root, 'cat-file', '-e', merge_sha + '^{commit}')
    # A retry of this or an older merge must not allocate another revision.
    covered = recorded and merge_sha and subprocess.run(
        ['git', '-C', str(root), 'merge-base', '--is-ancestor', merge_sha, recorded],
        stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0
    archive = archive_builder.build(root, build_day, force=bool(merge_sha and not covered))
    render(root, archive, recorded if covered or not merge_sha else merge_sha)
    return archive


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--root', type=Path, default=Path(__file__).resolve().parents[1])
    parser.add_argument('--merge-sha')
    parser.add_argument('--archive', type=Path, help='Initialize from an existing archive without building')
    args = parser.parse_args()
    root = args.root.resolve()
    if args.archive:
        archive = (root / args.archive).resolve()
        render(root, archive, args.merge_sha)
    else:
        archive = update(root, args.merge_sha)
    print(archive.relative_to(root).as_posix())
