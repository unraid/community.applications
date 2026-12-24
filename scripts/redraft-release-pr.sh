#!/bin/bash
# Return the open PR of an automation branch to draft before content nobody has seen is pushed to it.
# Run it with the new content as HEAD: GH_TOKEN=... GITHUB_REPOSITORY=... redraft-release-pr.sh BRANCH
set -euo pipefail
branch="$1"
if git diff --quiet "refs/remotes/origin/$branch" HEAD -- 2>/dev/null; then
	echo "The content of $branch does not change."
	exit 0
fi
ready="$(gh pr list --repo "$GITHUB_REPOSITORY" --state open --base master --head "$branch" \
	--json number,isDraft,isCrossRepository --jq '.[] | select((.isDraft or .isCrossRepository) | not) | .number')"
for number in $ready; do
	gh pr ready "$number" --repo "$GITHUB_REPOSITORY" --undo
done
