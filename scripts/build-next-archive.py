#!/usr/bin/env python3
"""Build an Unraid-compatible next snapshot from the source package contents."""
from __future__ import annotations
import argparse
from datetime import date, datetime, timedelta
from zoneinfo import ZoneInfo
from pathlib import Path
import shutil
import re
import subprocess
import tempfile
import tarfile
import hashlib

SOURCE = Path('source/community.applications')
PLUGIN = Path('usr/local/emhttp/plugins/community.applications')


def git(root, *args):
    return subprocess.check_output(['git', '-C', str(root), *args], text=True).strip()


def revision_number(suffix: str) -> int:
    value = 0
    for letter in suffix:
        value = value * 26 + ord(letter) - ord('a') + 1
    return value


def revision_suffix(value: int) -> str:
    suffix = ''
    while value:
        value, digit = divmod(value - 1, 26)
        suffix = chr(ord('a') + digit) + suffix
    return suffix


# Packages on next have their own names in the repository, so they never clash with a release.
NEXT = 'community.applications-next-'
RELEASE = 'community.applications-'


def published_archives(root: Path, prefix: str = RELEASE):
    entries = []
    for path in (root / 'archive').glob(f'{prefix}*-x86_64-1.txz'):
        match = re.fullmatch(re.escape(prefix) + r'(\d{4}\.\d{2}\.\d{2})([a-z]*)-x86_64-1\.txz', path.name)
        if not match:
            continue
        try:
            day = datetime.strptime(match[1], '%Y.%m.%d').date()
        except ValueError:
            continue
        entries.append((day, revision_number(match[2]), path))
    return sorted(entries)


def package_contents(path: Path):
    """Compare installable contents, excluding source-time-only tar metadata."""
    with tarfile.open(path, 'r:*') as package:
        contents = []
        for entry in package.getmembers():
            digest = None
            if entry.isfile():
                stream = package.extractfile(entry)
                digest = hashlib.sha256(stream.read()).hexdigest()
            contents.append((entry.name, entry.type, entry.mode, entry.uid, entry.gid,
                             entry.uname, entry.gname, entry.linkname, digest))
        return sorted(contents)


def same_payload(previous: Path, candidate: Path) -> bool:
    try:
        return package_contents(previous) == package_contents(candidate)
    except (tarfile.TarError, EOFError):
        return False


def build(root: Path, build_day: date | None = None, force: bool = False, prefix: str = RELEASE,
          current: str = '') -> Path:
    """Build the package, with a version newer than its earlier archives and the current version."""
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
    build_day = build_day or datetime.now(ZoneInfo('America/Toronto')).date()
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
        previous = published_archives(root, prefix)
        latest = previous[-1] if previous else None
        # No new revision for duplicate payloads or changes to excluded metadata,
        # even if the retry happens on a later day.
        if not force and latest and same_payload(latest[2], candidate):
            return latest[2]
        # Never go backwards relative to the latest archive or the version servers already have.
        used = [latest[:2]] if latest else []
        if match := re.fullmatch(r'(\d{4}\.\d{2}\.\d{2})([a-z]*)', current):
            used.append((datetime.strptime(match[1], '%Y.%m.%d').date(), revision_number(match[2])))
        newest = max(used, default=None)
        day = max(build_day, newest[0]) if newest else build_day
        number = newest[1] + 1 if newest and newest[0] == day else 0
        # Unraid compares plugin versions lexically: aa would sort before z.
        if number > 26:
            day += timedelta(days=1)
            number = 0
        version = day.strftime('%Y.%m.%d') + revision_suffix(number)
        destination = root / 'archive' / f'{prefix}{version}-x86_64-1.txz'
        destination.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(candidate, destination)
    return destination


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--root', type=Path, default=Path(__file__).resolve().parents[1])
    args = parser.parse_args()
    archive = build(args.root, prefix=NEXT)
    # stdout is a single repo-relative path for the workflow publisher.
    print(archive.relative_to(args.root.resolve()).as_posix())
