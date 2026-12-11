#!/usr/bin/env bash
# Workflow-only publisher: regenerate and push just the next branch manifest.
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"
manifest='source/community.applications/usr/local/emhttp/plugins/community.applications/ca.md5'
python3 scripts/update-ca-md5.py
git add -- "$manifest"
if git diff --cached --quiet -- "$manifest"; then
  echo 'ca.md5 is unchanged; no commit needed.'
  exit 0
fi
git -c user.name='github-actions[bot]' \
    -c user.email='41898282+github-actions[bot]@users.noreply.github.com' \
    commit --only -m 'chore: refresh Community Applications checksums' -- "$manifest"
# Never force-push. A concurrent next update fails safely; its queued run retries
# from a fresh checkout and regenerates the hashes instead of reusing stale ones.
git push origin HEAD:refs/heads/next
