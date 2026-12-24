#!/usr/bin/env bash
# Workflow-only generator. Run after refresh-ca-md5.sh has committed current hashes.
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"
archive="$(python3 scripts/update-next-plugin.py --merge-sha "${CA_NEXT_MERGE_SHA:-}")"
manifest=plugins/community.applications.plg
notes=plugins/CHANGES.md
git add -- "$archive" "$manifest" "$notes"
if git diff --cached --quiet -- "$archive" "$manifest" "$notes"; then
  echo 'Source archive and next installer are unchanged; no commit needed.'
  exit 0
fi
git -c user.name='github-actions[bot]' \
    -c user.email='41898282+github-actions[bot]@users.noreply.github.com' \
    commit --only -m 'chore: update next Community Applications package' -- "$archive" "$manifest" "$notes"
