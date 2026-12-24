#!/usr/bin/env python3
"""Build the beta package and write its version, md5 and change log into the installer.

The change log lists the titles of the pull requests merged into beta, in plain English. It is
a draft to edit: edits made on the open package PR, or on beta after it merges, are kept, and
later packages only add what was merged since. Rebased commits do not name their pull request,
so each is described by its own subject.
"""
from pathlib import Path
import argparse
import hashlib
import importlib.util
import re
import subprocess

spec = importlib.util.spec_from_file_location('next_archive', Path(__file__).with_name('build-next-archive.py'))
archive_builder = importlib.util.module_from_spec(spec)
spec.loader.exec_module(archive_builder)

INSTALLER = 'plugins/community.applications.plg'
CHECKSUMS = f'{archive_builder.SOURCE / archive_builder.PLUGIN}/ca.md5'
MARKER = re.compile(r'<!-- beta-merge: ([0-9a-f]{40}) -->\n')
VERSION = re.compile(r'(<!ENTITY version\s+")([^"]+)(">)')
MD5 = re.compile(r'(<!ENTITY md5\s+")([^"]+)(">)')
CHANGES = '<CHANGES>\n'
NEXT_URL = '&github;/next/'
ENTRY = re.compile(r'###(\S+)\n(.*?)(?=^###|^</CHANGES>)', re.S | re.M)
# These branches carry other pull requests, which are listed themselves.
CARRIERS = re.compile(r'/(next|beta|automation/\S+)$')
KINDS = {'feat': 'Added', 'fix': 'Fixed', 'build': 'Chore', 'chore': 'Chore', 'ci': 'Chore',
	'docs': 'Chore', 'style': 'Chore', 'test': 'Chore'}
git = archive_builder.git


def plain(text):
	"""Drop links and PR numbers, and escape for a Markdown view inside XML."""
	text = re.sub(r'!?\[([^\]]*)\]\([^)]*\)', r'\1', text)
	text = re.sub(r'\s*\((?:(?:[\w.-]+/[\w.-]+)?#\d+(?:,\s*)?)+\)', '', text)
	text = re.sub(r'<?https?://[^\s>)]+>?', '', text)
	text = re.sub(r'\s+', ' ', text.replace('`', '')).strip()
	for _ in range(2):
		text = text.replace('&', '&amp;').replace('<', '&lt;').replace('>', '&gt;')
	return text


def from_title(title):
	title = re.sub(r'\s*\((?:beta|next)\)\s*$', '', title.strip())
	match = re.match(r'(\w+)(?:\([^)]*\))?!?:\s*(.+)', title)
	kind, text = (KINDS.get(match[1].lower(), 'Changed'), match[2]) if match else ('Changed', title)
	return f'{kind}: {text[:1].upper()}{text[1:]}'


def merged(root, base, head):
	"""List (commit, number, title) for each change merged since base, oldest first."""
	# Not git(): it strips the output, and Python counts these separators as whitespace.
	log = subprocess.check_output(['git', '-C', str(root), 'log', '--reverse', '--topo-order',
		'--format=%H%x1f%P%x1f%s%x1f%b%x1e', f'{base}..{head}'], text=True)
	found, inside = [], set()
	for record in log.split('\x1e')[:-1]:
		commit, parents, subject, body = record.lstrip('\n').split('\x1f')
		merge = re.match(r'Merge pull request #(\d+) from (\S+)', subject)
		squash = re.search(r'\s\(#(\d+)\)$', subject)
		if merge:
			if not CARRIERS.search(merge[2]):
				inside.update(git(root, 'rev-list', f'{commit}^1..{commit}^2').split())
				found.append((commit, merge[1], body.strip().split('\n')[0] or merge[2].split('/')[-1]))
		elif ' ' not in parents:
			found.append((commit, squash and squash[1], subject[:squash.start()] if squash else subject))
	# Commits that arrived through a listed pull request are described by it, unless beta had them first.
	inside.difference_update(git(root, 'rev-list', '--first-parent', f'{base}..{head}').split())
	return [change for change in found if change[0] not in inside or change[1]]


def bullets(root, base, head):
	"""A plain-English line for every merged change to what the package does."""
	return ['- ' + plain(from_title(title)) for commit, _, title in merged(root, base, head)
		if git(root, 'diff', '--name-only', f'{commit}^1', commit, '--',
			str(archive_builder.SOURCE), f':!{CHECKSUMS}')]


def exists(root, ref):
	return subprocess.run(['git', '-C', str(root), 'rev-parse', '-q', '--verify', ref],
		stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0


def ancestor(root, older, newer):
	return exists(root, older + '^{commit}') and subprocess.run(
		['git', '-C', str(root), 'merge-base', '--is-ancestor', older, newer]).returncode == 0


def draft(root, text, waiting, head, released_version):
	"""Return the unreleased entry's lines and the commit they cover, with any edits."""
	def newest(installer):
		entry = ENTRY.search(installer)
		return entry[1], entry[2].strip('\n').split('\n')

	version, current = newest(text)
	marker = MARKER.search(text)
	covered = marker[1] if marker and ancestor(root, marker[1], head) else None
	unreleased = current if marker and version > released_version else []
	if not exists(root, waiting):
		return unreleased, covered
	package = git(root, 'show', f'{waiting}:{INSTALLER}').replace('\r\n', '\n')
	marker = MARKER.search(package)
	if not marker or marker[1] == covered or not ancestor(root, marker[1], head) or (
			covered and not ancestor(root, covered, marker[1])):
		return unreleased, covered
	# An open package PR started from beta's entry at its marker, and may have been edited since.
	_, lines = newest(package)
	_, start = newest(git(root, 'show', f'{marker[1]}:{INSTALLER}').replace('\r\n', '\n'))
	if unreleased != start:
		# Beta's entry was edited or released meanwhile, so take only what the package PR added.
		lines = unreleased + [line for line in lines if line not in start and line not in unreleased]
	return lines, marker[1]


def unused_name(root, archive, others):
	"""next builds the same dated names, so step past any name it already uses."""
	taken = set()
	for ref in others:
		if exists(root, ref):
			taken.update(git(root, 'ls-tree', '--name-only', f'{ref}:archive').splitlines())
	if archive.name not in taken:
		return archive
	day, suffix = re.search(r'-(\d{4}\.\d{2}\.\d{2})([a-z]*)-', archive.name).groups()
	for number in range(archive_builder.revision_number(suffix) + 1, 27):
		name = f'community.applications-{day}{archive_builder.revision_suffix(number)}-x86_64-1.txz'
		if name not in taken and not (archive.parent / name).exists():
			return archive.rename(archive.with_name(name))
	raise ValueError(f'No package name left for {day}')


def substitute(pattern, value, text):
	text, count = pattern.subn(lambda match: match[1] + value + match[3], text)
	if count != 1:
		raise ValueError('Expected exactly one installer entity')
	return text


def update(root, head='HEAD', released='origin/master', waiting='origin/automation/beta-package',
		others=('origin/next', 'origin/automation/next-package'), build_day=None):
	"""Return the new package's path, or None when the installer already describes the source."""
	installer = root / INSTALLER
	text = installer.read_bytes().decode().replace('\r\n', '\n')
	before = set((root / 'archive').iterdir())
	archive = archive_builder.build(root, build_day)
	md5 = hashlib.md5(archive.read_bytes()).hexdigest()
	entry = ENTRY.search(text)
	# A package promoted from next matches the source but still needs our entry and addresses.
	if MD5.search(text)[2] == md5 and entry[1] == VERSION.search(text)[2] and NEXT_URL not in text:
		return None
	if archive not in before:
		archive = unused_name(root, archive, others)
	version = re.search(r'-(\d{4}\.\d{2}\.\d{2}[a-z]*)-', archive.name)[1]
	released_version = VERSION.search(git(root, 'show', f'{released}:{INSTALLER}'))[2]
	if version <= released_version:
		raise ValueError(f'Package {version} is not newer than the released {released_version}')

	head = git(root, 'rev-parse', '--verify', f'{head}^{{commit}}')
	lines, covered = draft(root, text, waiting, head, released_version)
	marked = MARKER.search(text)
	text = MARKER.sub('', text)
	entry = ENTRY.search(text)
	if marked and entry[1] > released_version:
		# Not released yet, so it moves to the new date.
		text = text[:entry.start()] + text[entry.end():]
	lines += [line for line in dict.fromkeys(bullets(root, covered or released, head)) if line not in lines]
	block = f'###{version}\n' + '\n'.join(lines or ['- Chore: Internal maintenance']) + '\n\n'
	if text.count(CHANGES) != 1:
		raise ValueError('Expected exactly one change log')
	text = text.replace(CHANGES, f'<!-- beta-merge: {head} -->\n{CHANGES}{block}')
	text = substitute(VERSION, version, substitute(MD5, md5, text))
	# A promotion from next brings its download addresses along; releases come from master.
	text = text.replace(NEXT_URL, '&github;/master/')
	installer.write_bytes(text.replace('\n', '\r\n').encode())
	return archive


if __name__ == '__main__':
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument('--root', type=Path, default=Path(__file__).resolve().parents[1])
	parser.add_argument('--head', default='HEAD', help='The beta commit being packaged')
	args = parser.parse_args()
	root = args.root.resolve()
	archive = update(root, args.head)
	if archive:
		print(archive.relative_to(root).as_posix())
