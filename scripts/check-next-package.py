#!/usr/bin/env python3
"""Check that the package a pull request adds holds the source it would be merged into.

GitHub checks out the merge of the pull request and next. After "Update branch" that has the newest
source with the package that was built before it, although the pull request counts as up to date.
"""
from pathlib import Path
import argparse
import importlib.util
import re
import subprocess
import sys

spec = importlib.util.spec_from_file_location('next_archive', Path(__file__).with_name('build-next-archive.py'))
builder = importlib.util.module_from_spec(spec)
spec.loader.exec_module(builder)

STALE = 'This package was not built from the newest source on next. Wait for the "Maintain next to beta promotion PR" action to rebuild it, or re-run that action.'


def check(root):
	installer = (root / 'plugins/community.applications.plg').read_bytes()
	version = re.search(rb'<!ENTITY version\s+"([^"]+)">', installer)[1].decode()
	named = root / 'archive' / f'{builder.NEXT}{version}-x86_64-1.txz'
	if not named.is_file():
		raise ValueError(f'The installer names {named.name}, which does not exist.')
	try:
		# Returns the newest archive when it has the same contents as the source, or else builds another.
		built = builder.build(root, prefix=builder.NEXT)
	except subprocess.CalledProcessError as error:
		# The checksums that go into the package do not match the source.
		raise ValueError(STALE) from error
	if built != named:
		raise ValueError(STALE)
	return named


if __name__ == '__main__':
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument('--root', type=Path, default=Path(__file__).resolve().parents[1])
	try:
		print(f'{check(parser.parse_args().root.resolve()).name} holds the newest source.')
	except ValueError as problem:
		sys.exit(f'::error::{problem}')
