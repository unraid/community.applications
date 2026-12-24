"""Write the change log entry for a next package from the titles of the merged pull requests.

An open package PR holds the entry so far, and its installer records the last merge it covers.
Each later merge adds its lines to that entry, so edits made on the package PR are kept.
Lines waiting in plugins/CHANGES.md go in too, and the package empties that file.
"""
from pathlib import Path
from xml.sax.saxutils import escape, unescape
import functools
import importlib.util
import re
import sys

# The release PR to master words its lines with the same code.
spec = importlib.util.spec_from_file_location('release', Path(__file__).with_name('release.py'))
release = importlib.util.module_from_spec(spec)
spec.loader.exec_module(release)

BRANCH = 'origin/automation/next-package'
MARKER = re.compile(rb'<!-- next-merge: ([0-9a-f]{40}) -->')
MAINTENANCE = '- Chore: Internal maintenance'


@functools.cache
def warn(message):
	# stdout carries the archive's path.
	print(f'::warning::{message}', file=sys.stderr)


def marker(installer):
	match = MARKER.search(installer)
	return match and match[1].decode()


def log(installer):
	return release.CHANGES.search(installer)[2].decode().replace('\r\n', '\n')


def waiting(root, recorded, branch=BRANCH):
	"""The last merge and the lines in a package PR that next does not have yet."""
	if not release.exists(root, branch):
		return None
	installer = release.show(root, branch, release.INSTALLER)
	start = release.git(root, 'merge-base', branch, 'HEAD')
	base = release.show(root, start, release.INSTALLER)
	covered = marker(installer)
	# The branch can outlive its merge, or start before the package that next has now.
	if not covered or covered == recorded or last_packaged(root, marker(base), start) != recorded:
		return None
	heading = f'###{release.VERSION.search(installer)[2].decode()}'
	first, _, rest = log(installer).lstrip('\n').partition('\n')
	earlier = log(base).lstrip('\n')
	# Only the first earlier heading ends the entry, so the entry can have headings of its own.
	text, found, below = rest.partition(earlier.partition('\n')[0] + '\n') if earlier else (rest, '', '')
	if first.rstrip() != heading or (earlier and not found):
		warn(f'The newest change log entry in the package PR has no {heading} line or does not end at the '
			'earlier entries, so it is written again from the pull request titles.')
		return None
	if found + below != earlier:
		warn('Edits to earlier change log entries in the package PR are not kept.')
	text = unescape(text, {'&quot;': '"', '&apos;': "'"}).strip('\n')
	return covered, [line for line in text.split('\n') if line != MAINTENANCE] if text.strip() else []


def written(root, ref):
	return release.notes(root, ref) if release.exists(root, f'{ref}:{release.NOTES}') else []


def last_packaged(root, recorded, merge_sha):
	"""The merge that the last package covers, also when next's installer lost its marker."""
	if recorded:
		return recorded
	for commit in release.git(root, 'log', '--full-history', '--format=%H', '-G', 'next-merge: ', merge_sha,
			'--', release.INSTALLER).split():
		for ref in (commit, f'{commit}^1'):
			found = release.exists(root, f'{ref}:{release.INSTALLER}') and marker(release.show(root, ref, release.INSTALLER))
			if found and release.ancestor(root, found, merge_sha):
				return found
	return None


def newest_merge(root, recorded, merge_sha):
	"""Keep an open package PR's merge when an older one is packaged again after it."""
	found = waiting(root, last_packaged(root, recorded, merge_sha))
	if found and release.ancestor(root, merge_sha, found[0]) and release.ancestor(root, found[0], 'HEAD'):
		return found[0]
	return merge_sha


def entry(root, version, recorded, merge_sha):
	"""The installer's change log entry for everything merged after the recorded merge."""
	recorded = last_packaged(root, recorded, merge_sha)
	start, lines = waiting(root, recorded) or (None, [])
	if not start or not release.ancestor(root, start, merge_sha):
		start, lines, added = recorded, [], written(root, 'HEAD')
		if not start or not release.ancestor(root, start, merge_sha):
			warn('No earlier next package was found, so only the newest merge is listed from its title.')
			start = f'{merge_sha}^1'
	else:
		# The package PR already took what the file held when it was built.
		taken = written(root, release.git(root, 'merge-base', BRANCH, 'HEAD'))
		added = [line for line in written(root, 'HEAD') if line not in taken]
	lines += added
	lines += [line for line in dict.fromkeys(release.bullets(root, start, merge_sha)) if line not in lines]
	text = '\n'.join([f'###{version}', *(lines or [MAINTENANCE]), '', ''])
	# The installer is XML with Windows line endings.
	return escape(text).replace('\n', '\r\n').encode()
