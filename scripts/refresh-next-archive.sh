#!/usr/bin/env bash
# Workflow-only publisher. Run after refresh-ca-md5.sh has committed current hashes.
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"
archive="$(python3 scripts/build-next-archive.py)"
git add -- "$archive"
if git diff --cached --quiet -- "$archive"; then
  echo 'Source archive is unchanged; no commit needed.'
  exit 0
fi
git -c user.name='github-actions[bot]' \
    -c user.email='41898282+github-actions[bot]@users.noreply.github.com' \
    commit --only -m 'chore: archive current Community Applications source' -- "$archive"
# Reject concurrent source updates rather than overwriting them.
git push origin HEAD:refs/heads/next
