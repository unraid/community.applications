#!/usr/bin/env bash
# Publish only generated package files to a checked pull request against next.
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"
: "${CA_NEXT_MERGE_SHA:?Expected the merge commit that triggered package generation}"
: "${CA_NEXT_BASE_SHA:?Expected the checked-out next head before package generation}"
: "${GITHUB_REPOSITORY:?Expected owner/repository}"
: "${CA_NEXT_PRS_FILE:?Expected the path for the list of included pull requests}"
branch='automation/next-package'

if [[ ! "$CA_NEXT_MERGE_SHA" =~ ^[0-9a-f]{40}$ ]] ||
   [[ ! "$CA_NEXT_BASE_SHA" =~ ^[0-9a-f]{40}$ ]] ||
   [[ "$(git rev-parse "${CA_NEXT_MERGE_SHA}^{commit}")" != "$CA_NEXT_MERGE_SHA" ]] ||
   [[ "$(git rev-parse "${CA_NEXT_BASE_SHA}^{commit}")" != "$CA_NEXT_BASE_SHA" ]] ||
   ! git merge-base --is-ancestor "$CA_NEXT_MERGE_SHA" "$CA_NEXT_BASE_SHA" ||
   ! git merge-base --is-ancestor "$CA_NEXT_BASE_SHA" HEAD; then
  echo 'Package branch must descend from the checked-out next head and source merge.' >&2
  exit 1
fi
if ! git diff --quiet || ! git diff --cached --quiet; then
  echo 'Commit all generated package changes before publication.' >&2
  exit 1
fi
if [[ "$(git rev-parse HEAD)" == "$CA_NEXT_BASE_SHA" ]]; then
  echo 'No generated package changes; no PR needed.'
  exit 0
fi
python3 scripts/update-ca-md5.py --check
python3 - "$CA_NEXT_BASE_SHA" <<'PY'
import re
import subprocess
import sys

base = sys.argv[1]
rows = subprocess.check_output(['git', 'diff', '--name-status', '-z', base, 'HEAD']).split(b'\0')
changes = list(zip(rows[0::2], rows[1::2])) if rows[-1] == b'' else []
if not changes:
    raise SystemExit('Generated package PR has no changes')
allowed = re.compile(rb'archive/community\.applications-next-\d{4}\.\d{2}\.\d{2}[a-z]*-x86_64-1\.txz$')
manifest = b'source/community.applications/usr/local/emhttp/plugins/community.applications/ca.md5'
installer = b'plugins/community.applications.plg'
notes = b'plugins/CHANGES.md'
archives = []
seen = set()
for status, name in changes:
    if name in seen:
        raise SystemExit('Duplicate generated path')
    seen.add(name)
    if name in (manifest, installer, notes):
        if status != b'M':
            raise SystemExit(f'Expected modified generated file: {name.decode()}')
    elif allowed.fullmatch(name):
        if status != b'A':
            raise SystemExit(f'Expected new package archive: {name.decode()}')
        archives.append(name)
    else:
        raise SystemExit(f'Unexpected package PR file: {name.decode()}')
if installer not in seen or len(archives) != 1:
    raise SystemExit('Package PR must change the installer and add one TXZ')
print('Generated PR paths: ' + ', '.join(name.decode() for _, name in changes))
PY

# The lease is the commit the change log was built from, so an edit pushed since then is never lost.
seen="$(git rev-parse -q --verify "refs/remotes/origin/$branch" || true)"
if [[ -n "$seen" ]] && git diff --quiet HEAD "$seen"; then
  echo 'Generated package branch already has the current files.'
elif ! git push "--force-with-lease=refs/heads/$branch:$seen" origin "HEAD:refs/heads/$branch"; then
  echo "::error::Could not update $branch. If it was edited or its PR was merged during this run, re-run the job." >&2
  exit 1
fi

existing="$(gh pr list --repo "$GITHUB_REPOSITORY" --base next --head "$branch" --state open --json number --jq '.[0].number // empty')"
body="$(mktemp)"
updated="$(mktemp)"
trap 'rm -f "$body" "$updated"' EXIT
if [[ ! -s "$CA_NEXT_PRS_FILE" ]]; then
  echo '::warning::The list of included pull requests could not be built, so the package PR may not show every PR.'
fi
if [[ -n "$existing" && ! -s "$CA_NEXT_PRS_FILE" ]]; then
  echo "Updated package PR #$existing, but not its list."
  exit 0
fi
if [[ -n "$existing" ]]; then
  # Replace only the generated list; keep anything a maintainer added to the description.
  gh api "repos/$GITHUB_REPOSITORY/pulls/$existing" --jq '.body // ""' > "$body"
  node "$(dirname "${BASH_SOURCE[0]}")/next-package-prs.cjs" "$body" "$CA_NEXT_PRS_FILE" > "$updated"
  gh api --method PATCH "repos/$GITHUB_REPOSITORY/pulls/$existing" -F "body=@$updated" --silent
  echo "Updated package PR #$existing."
  exit 0
fi
if [[ -s "$CA_NEXT_PRS_FILE" ]]; then
  included="$(cat "$CA_NEXT_PRS_FILE")"
else
  # The next successful run replaces this section with the list.
  included="<!-- ca-next-package:start -->
Update the next package to \`${CA_NEXT_BASE_SHA:0:7}\`. The list of included pull requests could not be built.
<!-- ca-next-package:end -->"
fi
cat > "$body" <<BODY
$included

## Generated files
This PR contains only the refreshed \`ca.md5\` (when needed), one TXZ archive, \`plugins/community.applications.plg\`, and an emptied \`plugins/CHANGES.md\` (when it held lines). The source change is already on \`next\`.

## Change log
The newest entry in \`plugins/community.applications.plg\` comes from \`plugins/CHANGES.md\` and the titles of the merged pull requests. You can edit its lines on this branch, but keep its \`###\` version line: later merges keep your edits and only add lines. That file is XML, so write & as \`&amp;\`. Avoid < and >, or write them as \`&amp;lt;\` and \`&amp;gt;\` so they show as text. Edits to earlier entries are not kept.

## Verification
The next PR lint, test and memory checks must pass before this package update can merge. The package generator checked the checksum manifest and allowed file paths.

## Risk
Review the generated archive and installer together. The PR does not merge automatically.
BODY
gh pr create --repo "$GITHUB_REPOSITORY" --base next --head "$branch" \
  --title 'chore(next): update package and installer' --body-file "$body"
