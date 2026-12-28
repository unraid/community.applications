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
# Every check is printed as it runs: what it tests, how, and whether it passed. The end of
# the output lists the result of each group and repeats the failures.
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

# The lines that report one check. "✓ PASSED" and "✗ FAILED" are about a whole test.
pass_line='✓ PASS\(:\| —\|$\)'
fail_line='✗ FAIL\(:\| —\|$\)'

# Run one test, show its output while it runs, and keep what failed for the end.
run_test() {
	local name="$1" log recap left passed="" start=$SECONDS
	shift
	log="$(mktemp "$TMPDIR/log.XXXXXX")"
	echo
	echo "════ RUNNING $name"
	if "$@" 2>&1 | tee "$log"; then
		passed=yes
		# A test that checked nothing is not a pass.
		if ! grep -q "$pass_line" "$log"; then
			echo "This test ended without checking anything" | tee -a "$log"
			passed=""
		fi
	fi
	if [ -n "$passed" ]; then
		echo "════ PASSED  $name ($((SECONDS - start))s)"
	else
		echo "════ FAILED  $name ($((SECONDS - start))s)"
		{
			echo "FAILED  $name"
			# The failed checks with the lines that say what they test, or the end of the output if it crashed.
			recap="$(grep -B 2 -A 2 '✗ FAIL' "$log" || tail -n 25 "$log")"
			recap="$(head -n 200 <<<"$recap")"
			sed 's/^/      /' <<<"$recap"
			left=$(($(grep -c "$fail_line" "$log") - $(grep -c "$fail_line" <<<"$recap")))
			[ "$left" -eq 0 ] || echo "      … and $left more failed checks, shown in the output above"
		} >"$TMPDIR/failures.$(basename "$name")"
		return 1
	fi
}

# Show a group's log while the group runs.
follow() {
	local pid="$1" log="$2" shown=0 size running=yes
	while [ -n "$running" ]; do
		kill -0 "$pid" 2>/dev/null || running=""
		size=$(($(wc -c <"$log")))
		if [ "$size" -gt "$shown" ]; then
			tail -c "+$((shown + 1))" "$log" | head -c "$((size - shown))"
			shown=$size
		fi
		[ -z "$running" ] || sleep 0.2
	done
}

php_tests() {
	local status=0 include="$work/webgui/emhttp/plugins/dynamix/include" ref file test
	# Same pinned webgui files as the GitHub workflow.
	ref="$(sed -n '/repository: unraid\/webgui/{n;s/.*ref: *//p;}' .github/workflows/tests.yml)"
	mkdir -p "$include"
	for file in MarkdownInterface Markdown MarkdownExtra; do
		curl -fsS --retry 2 -o "$include/$file.php" \
			"https://raw.githubusercontent.com/unraid/webgui/$ref/emhttp/plugins/dynamix/include/$file.php" || {
			echo "FAILED  could not download $file.php from unraid/webgui, so no PHP test ran" | tee "$TMPDIR/failures.download"
			return 1
		}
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
	local status=0 test name pids=""
	# These are the slowest tests and each works in its own temporary folder, so they run side by side.
	for test in tests/test_*.py; do
		name="$(basename "$test" .py)"
		if [ "$test" = tests/test_docker_uninstall_batch.py ]; then
			set -- python3 "$test" # a plain script without test cases
		else
			set -- python3 -m unittest discover -s tests -p "$name.py"
		fi
		run_test "$test" "$@" >"$TMPDIR/$name.out" 2>&1 &
		pids="$pids $!"
	done
	set -- $pids
	for test in tests/test_*.py; do
		follow "$1" "$TMPDIR/$(basename "$test" .py).out"
		wait "$1" || status=1
		shift
	done
	return $status
}

memory_test() {
	run_test "tests/unraid_memory_limit.php" send_memory_test
}

send_memory_test() {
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
# Their output is shown one group at a time.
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
	echo
	echo "════════ $group"
	follow "$1" "$work/$group.log"
	wait "$1" || failed="$failed $group"
	shift
done

echo
echo "════════ Summary"
for group in $groups; do
	case " $failed " in
		*" $group "*) result=FAILED ;;
		*) result=passed ;;
	esac
	echo "$result  $group: $(grep -c "$pass_line" "$work/$group.log") checks passed, $(grep -c "$fail_line" "$work/$group.log") failed"
done
for group in $groups; do
	for file in "$work/$group"/failures.*; do
		[ ! -s "$file" ] || { echo; cat "$file"; }
	done
done
echo
if [ -n "$failed" ]; then
	echo "FAILED:$failed"
	exit 1
fi
echo "ALL TESTS PASSED"
