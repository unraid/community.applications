#!/usr/bin/env python3
"""Prepare the two release branches, and check what they contain.

release        Merge beta into the release branch and add the titles of newly merged pull
               requests to plugins/CHANGES.md, in plain English. The branch only ever grows,
               so edits made to CHANGES.md on it are kept.
package        On master: build the TXZ, take over beta's installer, move CHANGES.md into its
               change log under the package's date, and empty CHANGES.md.
check-release  Fail unless HEAD is beta with master's packages and installer, plus CHANGES.md.
check-package  Fail unless HEAD only adds the package that master's source produces.
"""
from pathlib import Path
import argparse
import hashlib
import importlib.util
import os
import re
import subprocess
import xml.etree.ElementTree as ElementTree

spec = importlib.util.spec_from_file_location('next_archive', Path(__file__).with_name('build-next-archive.py'))
archive_builder = importlib.util.module_from_spec(spec)
spec.loader.exec_module(archive_builder)
git = archive_builder.git

INSTALLER = 'plugins/community.applications.plg'
NOTES = 'plugins/CHANGES.md'
PAYLOAD = archive_builder.SOURCE / archive_builder.PLUGIN
CHECKSUMS = f'{PAYLOAD}/ca.md5'
HEADER = '<!-- Release notes. The release PR to master fills this in from merged PR titles: edit it there, not in other PRs. -->\n'
ARCHIVE = re.compile(r'archive/community\.applications-(\d{4}\.\d{2}\.\d{2}[a-z]*)-x86_64-1\.txz')
VERSION = re.compile(rb'(<!ENTITY version\s+")([^"]+)(">)')
MD5 = re.compile(rb'(<!ENTITY md5\s+")([^"]+)(">)')
CHANGES = re.compile(rb'(<CHANGES>\r?\n)(.*?)(</CHANGES>)', re.S)
# These branches carry other pull requests, which are listed themselves.
CARRIERS = re.compile(r'/(next|beta|automation/\S+)$')
KINDS = {'feat': 'Added', 'fix': 'Fixed', 'build': 'Chore', 'chore': 'Chore', 'ci': 'Chore',
	'docs': 'Chore', 'style': 'Chore', 'test': 'Chore'}


def show(root, ref, path):
	return subprocess.check_output(['git', '-C', str(root), 'show', f'{ref}:{path}'])


def exists(root, ref):
	return subprocess.run(['git', '-C', str(root), 'rev-parse', '-q', '--verify', ref],
		stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0


def ancestor(root, older, newer):
	return subprocess.run(['git', '-C', str(root), 'merge-base', '--is-ancestor', older, newer]).returncode == 0


def plain(text):
	"""Drop links and PR numbers, and keep angle brackets from being read as HTML."""
	text = re.sub(r'!?\[([^\]]*)\]\([^)]*\)', r'\1', text)
	text = re.sub(r'\s*\((?:(?:[\w.-]+/[\w.-]+)?#\d+(?:,\s*)?)+\)', '', text)
	text = re.sub(r'<?https?://[^\s>)]+>?', '', text)
	text = re.sub(r'\s+', ' ', text.replace('`', '')).strip()
	return text.replace('&', '&amp;').replace('<', '&lt;').replace('>', '&gt;')


def from_title(title):
	title = re.sub(r'\s*\((?:beta|next)\)\s*$', '', title.strip())
	match = re.match(r'(\w+)(?:\([^)]*\))?!?:\s*(.+)', title)
	kind, text = (KINDS.get(match[1].lower(), 'Changed'), match[2]) if match else ('Changed', title)
	return f'{kind}: {text[:1].upper()}{text[1:]}'


def merged(root, base, head):
	"""List (commit, title) for each change merged since base, oldest first."""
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
	# Commits that arrived through a listed pull request are described by it, unless head had them first.
	inside.difference_update(git(root, 'rev-list', '--first-parent', f'{base}..{head}').split())
	return [(commit, title) for commit, number, title in found if commit not in inside or number]


def matters(root, commit):
	"""Whether a commit changes the plugin or the installer's scripts, not only release details."""
	files = git(root, 'diff', '--name-only', f'{commit}^1', commit, '--',
		str(archive_builder.SOURCE), INSTALLER, f':!{CHECKSUMS}').splitlines()
	if files != [INSTALLER]:
		return bool(files)
	before = show(root, f'{commit}^1', INSTALLER)
	return installer_for(show(root, commit, INSTALLER), before) != installer_for(before, before)


def bullets(root, base, head):
	"""A plain-English line for every merged change to what gets installed."""
	return ['- ' + plain(from_title(title)) for commit, title in merged(root, base, head) if matters(root, commit)]


def notes(root, ref):
	"""The lines waiting in CHANGES.md. The hand-kept list it replaces is ignored."""
	text = show(root, ref, NOTES).decode().replace('\r\n', '\n')
	if text.startswith('# Community Applications'):
		return []
	text = re.sub(r'<!--.*?-->', '', text, flags=re.S).strip('\n')
	return text.split('\n') if text.strip() else []


def notes_file(lines):
	return (HEADER + ''.join(line + '\n' for line in ([''] + lines if lines else []))).encode()


def installer_for(beta, master):
	"""Beta's installer with master's release details, so only changes to its scripts differ."""
	for pattern in (VERSION, MD5, CHANGES):
		value = pattern.search(master)[2]
		beta, count = pattern.subn(lambda match: match[1] + value + match[3], beta)
		if count != 1:
			raise ValueError('Expected exactly one version, md5 and change log in the installer')
	# next points at its own branch and records its own merges.
	beta = beta.replace(b'&github;/next/', b'&github;/master/')
	return re.sub(rb'<!-- next-merge: [0-9a-f]{40} -->\r?\n', b'', beta)


def stage(root, path, data):
	"""Write and stage exact bytes; git add could convert the installer's line endings."""
	(root / path).write_bytes(data)
	blob = subprocess.run(['git', '-C', str(root), 'hash-object', '-w', '--no-filters', '--stdin'],
		input=data, stdout=subprocess.PIPE, check=True).stdout.decode().strip()
	mode = '100755' if os.access(root / path, os.X_OK) else '100644'
	git(root, 'update-index', '--add', '--cacheinfo', f'{mode},{blob},{path}')


def release(root, beta='origin/beta', master='origin/master', branch='origin/automation/release'):
	"""Check out the updated release branch. Return False when beta has nothing for master."""
	if ancestor(root, beta, master):
		return False
	start = branch if exists(root, branch) and not ancestor(root, branch, master) else master
	lines = notes(root, start)
	before = notes(root, git(root, 'merge-base', start, master))
	if before != notes(root, master):
		# A package took these lines after this branch picked them up.
		lines = [line for line in lines if line not in before]
	lines += [line for line in dict.fromkeys(bullets(root, start, beta)) if line not in lines]
	# Installer changes wait for the package PR, so they go live together with their TXZ.
	files = {NOTES: notes_file(lines), INSTALLER: show(root, master, INSTALLER)}
	git(root, 'checkout', '-q', '--detach', start)
	for ref in (master, beta):
		if ancestor(root, ref, 'HEAD'):
			continue
		# Conflicts are expected in the release files, which are all replaced below.
		subprocess.run(['git', '-C', str(root), 'merge', '-q', '--no-ff', '--no-commit', ref],
			stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
		if not (root / git(root, 'rev-parse', '--git-path', 'MERGE_HEAD')).exists():
			raise ValueError(f'Could not start merging {ref}')
		git(root, 'rm', '-rqf', '--ignore-unmatch', 'archive')
		git(root, 'checkout', master, '--', 'archive')
		for path, data in files.items():
			stage(root, path, data)
		conflicts = set(git(root, 'diff', '--name-only', '--diff-filter=U').split('\n')) - {'', CHECKSUMS}
		if conflicts:
			raise ValueError(f'Merging {ref} conflicts in: ' + ', '.join(sorted(conflicts)))
		subprocess.run(['python3', str(Path(__file__).with_name('update-ca-md5.py')), str(root / PAYLOAD)],
			check=True, stdout=subprocess.DEVNULL)
		git(root, 'add', '--', CHECKSUMS)
		git(root, 'commit', '-q', '-m', f'chore: merge {ref.split("/", 1)[-1]} into the release')
	return bool(git(root, 'diff', '--name-only', master, 'HEAD'))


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


def released_installer(root, ref, beta):
	"""Beta's installer as of the last beta commit that ref contains."""
	return show(root, git(root, 'merge-base', ref, beta), INSTALLER)


def packaged(root, ref, beta, version, md5, entry):
	"""The exact installer for a package: beta's scripts, this release's details, the earlier change log."""
	current = show(root, ref, INSTALLER)
	installer = installer_for(released_installer(root, ref, beta), current)
	for pattern, value in ((VERSION, version), (MD5, md5), (CHANGES, entry + CHANGES.search(current)[2])):
		installer = pattern.sub(lambda match: match[1] + value + match[3], installer)
	return installer


def digest(path):
	return hashlib.md5(path.read_bytes()).hexdigest().encode()


def package(root, beta='origin/beta', others=('origin/next', 'origin/automation/next-package'), build_day=None):
	"""Return the new package's path, or None when the installer already has this source."""
	current = show(root, 'HEAD', INSTALLER)
	existing = set((root / 'archive').iterdir())
	archive = archive_builder.build(root, build_day)
	if MD5.search(current)[2] == digest(archive):
		if installer_for(released_installer(root, 'HEAD', beta), current) == current:
			return None
		# Only the installer's scripts changed; servers need a new version to pick them up.
		archive = archive_builder.build(root, build_day, force=True)
	if archive not in existing:
		archive = unused_name(root, archive, others)
	version = ARCHIVE.fullmatch(f'archive/{archive.name}')[1].encode()
	released = VERSION.search(current)[2]
	if version <= released:
		raise ValueError(f'Package {version.decode()} is not newer than {released.decode()}')
	lines = notes(root, 'HEAD') or ['- Chore: Internal maintenance']
	entry = '\n'.join([f'###{version.decode()}', *lines, '', ''])
	# The installer is XML.
	entry = entry.replace('&', '&amp;').replace('<', '&lt;').replace('>', '&gt;').replace('\n', '\r\n').encode()
	stage(root, INSTALLER, packaged(root, 'HEAD', beta, version, digest(archive), entry))
	stage(root, NOTES, notes_file([]))
	git(root, 'add', '--', f'archive/{archive.name}')
	return archive


def changed(root, base):
	rows = git(root, 'diff', '--no-renames', '--name-status', base, 'HEAD').splitlines()
	return {path: status for status, path in (row.split('\t', 1) for row in rows)}


def check_release(root, beta='origin/beta', master='origin/master'):
	if not ancestor(root, master, 'HEAD'):
		raise ValueError('The release branch does not contain the current master')
	source = git(root, 'merge-base', 'HEAD', beta)
	extra = [path for path in changed(root, source)
		if path not in (NOTES, INSTALLER, CHECKSUMS) and not path.startswith('archive/')]
	if extra:
		raise ValueError('These files differ from beta: ' + ', '.join(extra))
	if git(root, 'rev-parse', 'HEAD:archive') != git(root, 'rev-parse', f'{master}:archive'):
		raise ValueError('The release PR must not change packages')
	if show(root, 'HEAD', INSTALLER) != show(root, master, INSTALLER):
		raise ValueError('The release PR must not change the installer; that belongs in the package PR')
	subprocess.run(['python3', str(Path(__file__).with_name('update-ca-md5.py')), str(root / PAYLOAD), '--check'], check=True)


def check_package(root, beta='origin/beta', master='origin/master'):
	files = changed(root, master)
	archives = [path for path, status in files.items() if status == 'A' and ARCHIVE.fullmatch(path)]
	if len(archives) != 1 or files.get(INSTALLER) != 'M' or set(files) - {INSTALLER, NOTES, archives[0]}:
		raise ValueError('The package PR may only add one TXZ and change the installer and CHANGES.md: ' + ', '.join(files))
	installer, before = show(root, 'HEAD', INSTALLER), show(root, master, INSTALLER)
	version = ARCHIVE.fullmatch(archives[0])[1].encode()
	log, earlier = CHANGES.search(installer)[2], CHANGES.search(before)[2]
	if not log.endswith(earlier):
		raise ValueError('The package PR must keep the earlier change log entries')
	entry = log[:len(log) - len(earlier)]
	# Raw markup here could add commands that every server runs, or break the installer.
	if re.search(rb'[<>]|&(?!(?:amp|lt|gt|quot|apos);)', entry):
		raise ValueError('Write & as &amp;, < as &lt; and > as &gt; in the new change log entry')
	if entry.split(b'\n')[0].strip() != b'###' + version:
		raise ValueError('The new change log entry must start with the package version')
	if installer != packaged(root, master, beta, version, digest(root / archives[0]), entry):
		raise ValueError('Outside its new change log entry, the installer must be exactly as generated for this package')
	try:
		ElementTree.fromstring(installer)
	except ElementTree.ParseError as error:
		raise ValueError(f'The installer is not valid XML: {error}')
	if notes(root, 'HEAD'):
		raise ValueError('The package PR must empty CHANGES.md')
	# An unchanged payload makes the builder return the newest existing package.
	if archive_builder.build(root) != root / archives[0]:
		raise ValueError('The package does not match the source')


if __name__ == '__main__':
	parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
	parser.add_argument('command', choices=['release', 'package', 'check-release', 'check-package'])
	parser.add_argument('--root', type=Path, default=Path.cwd())
	args = parser.parse_args()
	root = args.root.resolve()
	try:
		if args.command == 'release':
			print('ready' if release(root) else '')
		elif args.command == 'package':
			archive = package(root)
			print(archive.relative_to(root).as_posix() if archive else '')
		else:
			{'check-release': check_release, 'check-package': check_package}[args.command](root)
			print('ok')
	except ValueError as error:
		raise SystemExit(f'::error::{error}')
