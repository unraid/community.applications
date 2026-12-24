#!/usr/bin/env bash
# Run the memory test in a container that stands in for an Unraid server.
#
# GitHub runs this on every pull request. It needs Docker on Linux. The container
# may create mounts, because the test isolates itself in a private mount namespace.
#
# Usage: ./scripts/run-memory-test-container.sh [--limit=512M]
set -euo pipefail

cd "$(dirname "$0")/.."
root="$PWD"
image="ca-memory-test"

docker build -t "$image" - < tests/container/Dockerfile

docker run --rm \
	--cap-add SYS_ADMIN --security-opt apparmor=unconfined \
	-v "$root/tests/unraid_memory_limit.php:/unraid_memory_limit.php:ro" \
	-v "$root/source/community.applications/usr/local/emhttp/plugins/community.applications:/usr/local/emhttp/plugins/community.applications:ro" \
	"$image" "$@"
