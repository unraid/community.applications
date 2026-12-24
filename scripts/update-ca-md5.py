#!/usr/bin/env python3
"""Generate the plugin payload's GNU md5sum-compatible manifest."""
import argparse
import hashlib
from pathlib import Path

PAYLOAD = Path('source/community.applications/usr/local/emhttp/plugins/community.applications')


def manifest(root: Path) -> str:
    entries = []
    for path in sorted(root.rglob('*')):
        relative = path.relative_to(root)
        # Match package-build exclusions; do not hash symlinks or the manifest itself.
        if (path.is_symlink() or not path.is_file() or relative == Path('ca.md5')
                or '.claude' in relative.parts or path.name == '.DS_Store'
                or path.name.startswith('._') or path.name == 'sftp-config.json'):
            continue
        digest = hashlib.md5(path.read_bytes()).hexdigest()
        name = './' + relative.as_posix()
        # GNU md5sum escapes filenames containing backslashes or newlines.
        escaped = '\\' in name or '\n' in name
        name = name.replace('\\', '\\\\').replace('\n', '\\n')
        entries.append(('\\' if escaped else '') + digest + '  ' + name + '\n')
    return ''.join(entries)


def update(root: Path, check: bool = False) -> bool:
    if not root.is_dir():
        raise ValueError(f'Plugin payload not found: {root}')
    expected = manifest(root)
    if not expected:
        raise ValueError('Refusing to write an empty plugin manifest')
    target = root / 'ca.md5'
    if target.exists() and target.read_text() == expected:
        return False
    if check:
        raise ValueError('ca.md5 does not match the current plugin payload')
    target.write_text(expected)
    return True


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('root', nargs='?', type=Path, default=PAYLOAD)
    parser.add_argument('--check', action='store_true')
    args = parser.parse_args()
    changed = update(args.root, args.check)
    print('Updated ca.md5' if changed else 'ca.md5 is current')
