#!/usr/bin/env bash
# Run every test: PHP, JavaScript, Python, and the memory test on an Unraid server.
#
# The memory test sends this checkout's plugin source to the server and runs it in
# a private mount namespace where the server's own files are read-only.
#
# That test runs this checkout's code as root on the server. Read-only mounts stop
# accidental writes, not hostile code, so only run it on code you would install there.
#
# The server comes from UNRAID_HOST, or from a .unraid-host file in this checkout
# or the main one (see install_pkg.sh). Without a server the run fails: a test that
# did not run is not a pass.
#
# Usage: ./scripts/run-tests.sh
set -uo pipefail

cd "$(dirname "$0")/.." || exit 1
root="$PWD"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

host="${UNRAID_HOST:-}"
main_checkout="$(dirname "$(git rev-parse --path-format=absolute --git-common-dir)")"
for file in "$root/.unraid-host" "$main_checkout/.unraid-host"; do
	if [ -z "$host" ] && [ -r "$file" ]; then
		host="$(sed -n '/^[[:space:]]*#/d; /^[[:space:]]*$/d; p; q' "$file" | tr -d '[:space:]')"
	fi
done

# Print a test's output only when it fails.
run_test() {
	local name="$1" log
	shift
	log="$(mktemp "$TMPDIR/log.XXXXXX")"
	if "$@" >"$log" 2>&1; then
		echo "ok    $name"
	else
		echo "FAIL  $name"
		sed 's/^/      /' "$log"
		return 1
	fi
}

php_tests() {
	local status=0 include="$work/webgui/emhttp/plugins/dynamix/include" ref file test
	# Same pinned webgui files as the GitHub workflow.
	ref="$(sed -n '/repository: unraid\/webgui/{n;s/.*ref: *//p;}' .github/workflows/next-promotion-pr.yml)"
	mkdir -p "$include"
	for file in MarkdownInterface Markdown MarkdownExtra; do
		curl -fsS --retry 2 -o "$include/$file.php" \
			"https://raw.githubusercontent.com/unraid/webgui/$ref/emhttp/plugins/dynamix/include/$file.php" || return 1
	done
	cp tests/fixtures/dynamix/Wrappers.php "$include/" || return 1
	export CA_TEST_DOCROOT="$work/webgui/emhttp"
	for test in tests/test_*.php; do
		if [ "$test" = tests/test_description_entities.php ]; then
			run_test "$test" php -d short_open_tag=1 "$test" "$include" "$CA_TEST_DOCROOT" || status=1
		else
			run_test "$test" php -d short_open_tag=1 "$test" || status=1
		fi
	done
	return $status
}

js_tests() {
	local status=0 test
	for test in tests/test_*.cjs tests/test_*.js; do
		run_test "$test" node "$test" || status=1
	done
	return $status
}

python_tests() {
	run_test "tests/test_*.py" python3 -m unittest discover -s tests -p 'test_*.py'
}

memory_test() {
	if [ -z "$host" ]; then
		echo "FAIL  no Unraid server set. Set UNRAID_HOST=user@host or create .unraid-host"
		return 1
	fi
	COPYFILE_DISABLE=1 tar --no-xattrs -cf - \
		-C "$root/tests" unraid_memory_limit.php \
		-C "$root/source/community.applications/usr/local/emhttp/plugins" community.applications |
		ssh -o BatchMode=yes -o ConnectTimeout=15 "$host" '
			dir="$(mktemp -d)" || exit 1
			trap "rm -rf \"$dir\"" EXIT
			tar -xf - -C "$dir" || { echo "FAIL  could not unpack the plugin on the server"; exit 1; }
			php "$dir/unraid_memory_limit.php" --source="$dir/community.applications"'
}

if [ -n "$host" ]; then
	echo "The memory test will run this checkout's code as root on the Unraid server"
fi

# The groups do not share files, so they run side by side, each with its own TMPDIR.
groups="php_tests js_tests python_tests memory_test"
pids=""
for group in $groups; do
	mkdir "$work/$group"
	( export TMPDIR="$work/$group"; "$group" ) >"$work/$group.log" 2>&1 &
	pids="$pids $!"
done

failed=""
set -- $pids
for group in $groups; do
	wait "$1" || failed="$failed $group"
	shift
	echo "== $group"
	cat "$work/$group.log"
done

echo
if [ -n "$failed" ]; then
	echo "FAILED:$failed"
	exit 1
fi
echo "ALL TESTS PASSED"
