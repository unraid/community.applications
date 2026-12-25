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
spec = importlib.util.spec_from_file_location('next_changelog', Path(__file__).with_name('next-changelog.py'))
changelog = importlib.util.module_from_spec(spec)
spec.loader.exec_module(changelog)
MANIFEST = Path('plugins/community.applications.plg')
MARKER = rb'<!-- next-merge: ([0-9a-f]{40}) -->'


def render(root, archive, merge_sha=None, entry=b''):
    match = re.fullmatch(re.escape(archive_builder.NEXT) + r'(\d{4}\.\d{2}\.\d{2}[a-z]*)-x86_64-1\.txz', archive.name)
    if not match or archive.parent.resolve() != (root / 'archive').resolve():
        raise ValueError('Expected a dated next archive')
    data = (root / 'plugins/community.applications.plg').read_bytes()
    data = re.sub(MARKER + rb'\r?\n', b'', data)
    replacements = [
        (rb'(<!ENTITY version\s+")[^"]+(">)', match[1].encode()),
        (rb'(<!ENTITY md5\s+")[^"]+(">)', hashlib.md5(archive.read_bytes()).hexdigest().encode()),
        (rb'(<!ENTITY pluginURL\s+")[^"]+(">)', b'https://raw.githubusercontent.com/&github;/next/plugins/&name;.plg'),
    ]
    for pattern, value in replacements:
        data, count = re.subn(pattern, lambda m: m[1] + value + m[2], data)
        if count != 1:
            raise ValueError('Expected exactly one installer entity')
    # Only the download has next's name. Servers save it under the usual name, because upgradepkg and
    # removepkg read the package name from there and would treat a new one as a second package.
    source = rb'https://raw\.githubusercontent\.com/&github;/(?:master|next)/archive/&name;-(?:next-)?&version;-x86_64-1\.txz'
    data, count = re.subn(source, b'https://raw.githubusercontent.com/&github;/next/archive/&name;-next-&version;-x86_64-1.txz', data)
    if count != 1:
        raise ValueError('Expected exactly one source archive URL')
    data, count = re.subn(rb'<CHANGES>[ \t]*\r?\n', lambda m: m[0] + entry, data)
    if count != 1:
        raise ValueError('Expected exactly one change log')
    if merge_sha:
        if not re.fullmatch('[0-9a-f]{40}', merge_sha):
            raise ValueError('Expected a full merge commit SHA')
        data = data.replace(b'<PLUGIN ', f'<!-- next-merge: {merge_sha} -->\r\n<PLUGIN '.encode(), 1)
    (root / MANIFEST).write_bytes(data)


def update(root, merge_sha=None, build_day=None):
    previous = root / MANIFEST
    installer = previous.read_bytes() if previous.exists() else b''
    marker = re.search(MARKER, installer)
    version = re.search(rb'<!ENTITY version\s+"([^"]+)">', installer)
    recorded = marker[1].decode() if marker else None
    if merge_sha:
        if not re.fullmatch('[0-9a-f]{40}', merge_sha):
            raise ValueError('Expected a full merge commit SHA')
        archive_builder.git(root, 'cat-file', '-e', merge_sha + '^{commit}')
    # A retry of this or an older merge must not allocate another revision.
    covered = recorded and merge_sha and subprocess.run(
        ['git', '-C', str(root), 'merge-base', '--is-ancestor', merge_sha, recorded],
        stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0
    if merge_sha and not covered:
        merge_sha = changelog.newest_merge(root, recorded, merge_sha)
    archive = archive_builder.build(root, build_day, force=bool(merge_sha and not covered),
                                    prefix=archive_builder.NEXT, current=version[1].decode() if version else '')
    entry = b''
    if merge_sha and not covered:
        built = archive.name.removeprefix(archive_builder.NEXT).removesuffix('-x86_64-1.txz')
        entry = changelog.entry(root, built, recorded, merge_sha)
        (root / changelog.release.NOTES).write_bytes(changelog.release.notes_file([]))
    render(root, archive, recorded if covered or not merge_sha else merge_sha, entry)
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
