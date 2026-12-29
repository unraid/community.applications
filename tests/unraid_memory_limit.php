<?php
/**
 * Does opening the CA home page, or clicking All Apps, exceed PHP's memory limit?
 *
 * Runs on an Unraid server, as root. scripts/run-tests.sh copies it there and runs it
 * with the rest of the tests. GitHub runs it in a container that stands in for a server,
 * see scripts/run-memory-test-container.sh. It cannot run directly on a GitHub runner, so
 * the name does not match the test_*.php pattern the workflow uses.
 *
 * Each step sends the real include/exec.php the same POST the browser sends, in its
 * own PHP process, and records the peak memory PHP counts against memory_limit.
 *
 * Steps run in a private mount namespace where every disk and folder of the server is
 * read-only. Only an empty /tmp, a copy of the CA settings folder and a copy of
 * include/memory_limit.php can be written. There is no nginx socket, so open browser
 * tabs are not notified, and no log socket, so nothing is added to the server's syslog.
 * The real feed is downloaded.
 *
 *   --source=DIR   test the plugin in DIR instead of the installed one
 *   --limit=512M   test this limit instead of the one memory_limit.php sets
 *
 * Exit code: 0 = every step fits, 1 = a step failed or the test could not run.
 */

const PLUGIN_DIR  = "/usr/local/emhttp/plugins/community.applications";
const EXEC_FILE   = PLUGIN_DIR."/include/exec.php";
const LIMIT_FILE  = PLUGIN_DIR."/include/memory_limit.php";
const CONFIG_DIR  = "/boot/config/plugins/community.applications";
const SOCKET      = "/var/run/nginx.socket";
const LOG_SOCKET  = "/dev/log";
const SYSLOG      = "/var/log/syslog";
const TEMP_FILES  = "/tmp/community.applications/tempFiles";
const WORK        = "/tmp/ca_memory_test";
const TAB_ID      = "memory-limit-test";
const RETRY_LIMIT = "1G"; // caps the repeat after an out of memory error, to protect the server
const LIMIT_REGEX = "/ini_set\(\s*'memory_limit'\s*,\s*'([^']+)'\s*\)/";

function stop(string $message, int $code = 1): never {
	echo "$message\n";
	exit($code);
}

function run(string $command): void {
	exec("$command 2>&1", $output, $status);
	if ( $status !== 0 ) stop("Setup failed: $command\n".implode("\n", $output));
}

function mb(int $bytes): string {
	return number_format($bytes / 1048576, 1)." MB";
}

$options = getopt("", ["limit:", "source:", "inside"]);

if ( ! is_file(EXEC_FILE) || ! is_file("/etc/unraid-version") ) stop("Needs an Unraid server with CA installed");
if ( posix_geteuid() !== 0 ) stop("Must be run as root");

$pluginSource = realpath($options['source'] ?? PLUGIN_DIR);
if ( ! $pluginSource || ! is_file("$pluginSource/include/exec.php") ) stop("No plugin found in --source");
if ( ! is_file("$pluginSource/include/memory_limit.php") ) stop("The plugin in --source has no include/memory_limit.php");
$source = file_get_contents("$pluginSource/include/memory_limit.php");
if ( preg_match_all(LIMIT_REGEX, $source, $match) !== 1 ) stop("Expected exactly one memory_limit ini_set in memory_limit.php");
$shipped = $match[1][0];
$limit   = $options['limit'] ?? $shipped;
if ( ! preg_match('/^\d+[KMG]?$/i', $limit) ) stop("Invalid limit: $limit");
$limitBytes = ini_parse_quantity($limit);

if ( ! isset($options['inside']) ) {
	passthru("unshare --mount --propagation private ".escapeshellarg(PHP_BINARY)." ".escapeshellarg(__FILE__)." --inside --source=".escapeshellarg($pluginSource)." --limit=".escapeshellarg($limit), $status);
	exit($status);
}

################################################################################
# Isolation. Every mount below is visible only in this namespace.              #
################################################################################

if ( readlink("/proc/self/ns/mnt") === readlink("/proc/1/ns/mnt") ) stop("Refusing to run outside a private mount namespace");

/** Mount points in this namespace, except kernel ones: path => is it read-only. */
function mounts(): array {
	$mounts = [];
	foreach ( file("/proc/self/mountinfo") as $line ) {
		$field = explode(" ", $line);
		$path  = stripcslashes($field[4]);
		// A later mount on the same path covers the earlier one.
		if ( ! preg_match('#^/(proc|sys|dev)(/|$)#', $path) ) $mounts[$path] = in_array("ro", explode(",", $field[5]), true);
	}
	return $mounts;
}

// CA also writes outside /tmp, for example to /boot/config/plugins/*.plg.
foreach ( mounts() as $path => $readOnly ) {
	if ( ! $readOnly ) exec("mount -o remount,bind,ro ".escapeshellarg($path)." 2>&1");
}
if ( $writable = array_keys(mounts(), false, true) ) stop("Refusing to run, still writable: ".implode(", ", $writable));

// Before /tmp is covered, because the source may be in it.
if ( $pluginSource !== PLUGIN_DIR ) run("mount --bind ".escapeshellarg($pluginSource)." ".PLUGIN_DIR);
run("mount -t tmpfs tmpfs /tmp");
mkdir(WORK);
run("cp -r ".CONFIG_DIR." ".WORK."/config");
run("mount --bind ".WORK."/config ".CONFIG_DIR);
if ( file_exists(SOCKET) ) run("mount --bind /dev/null ".SOCKET);
// Without the nginx socket every publish fails, and Unraid logs each failure: thousands of lines per run.
if ( file_exists(LOG_SOCKET) ) run("mount --bind /dev/null ".LOG_SOCKET);
if ( is_file(SYSLOG) ) {
	$marker = "ca_memory_test ".bin2hex(random_bytes(8));
	exec("logger -t ca_memory_test -- ".escapeshellarg($marker)." 2>&1");
	sleep(1); // rsyslogd writes the line a moment later
	exec("grep -qF -- ".escapeshellarg($marker)." ".SYSLOG, $output, $status);
	if ( $status !== 1 ) stop("Refusing to run, the server's syslog can still be written to");
}
// CA sets its own limit, so changing the limit means changing the file that sets it.
file_put_contents(WORK."/memory_limit.php", $source);
run("mount --bind ".WORK."/memory_limit.php ".LIMIT_FILE);

file_put_contents(WORK."/prepend.php", <<<'PHP'
<?php
$_POST = json_decode(getenv('CA_TEST_POST'), true);
$_SERVER['DOCUMENT_ROOT'] = '/usr/local/emhttp';
register_shutdown_function(function () {
	$peak  = memory_get_peak_usage(true);
	$error = error_get_last();
	$limit = ini_get('memory_limit');
	ini_set('memory_limit', '-1');
	$fatal = $error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true);
	file_put_contents(getenv('CA_TEST_RESULT'), json_encode(['peak' => $peak, 'limit' => $limit, 'fatal' => $fatal ? $error['message'] : null]));
});
PHP);

/** Send one POST to exec.php under the given limit. */
function request(array $post, string $limit): array {
	global $source, $shipped;
	// Any other limit is set without the check for a higher one, so that a lower one can be tested too.
	file_put_contents(LIMIT_FILE, $limit === $shipped ? $source : "<?php ini_set('memory_limit','$limit');");
	@unlink(WORK."/result.json");
	// CA raises its own limit after running out of memory. That must not help the next step pass.
	@unlink("/tmp/ca_memoryLimit.json");
	// Start low, so that the shipped file has to raise the limit whatever the server uses.
	$command = [PHP_BINARY, "-d", "memory_limit=128M", "-d", "auto_prepend_file=".WORK."/prepend.php", "-d", "error_log=".WORK."/php-errors", EXEC_FILE];
	$env     = array_merge(getenv(), ['CA_TEST_POST' => json_encode($post + ['tabId' => TAB_ID]), 'CA_TEST_RESULT' => WORK."/result.json"]);
	$process = proc_open($command, [["file", "/dev/null", "r"], ["file", WORK."/output", "w"], ["file", WORK."/stderr", "w"]], $pipes, "/", $env);
	if ( ! $process ) stop("Could not start PHP");
	proc_close($process);
	$result = json_decode((string)@file_get_contents(WORK."/result.json"), true);
	if ( ! $result ) $result = ['peak' => 0, 'limit' => $limit, 'fatal' => "PHP died without a result: ".file_get_contents(WORK."/stderr")];
	$result['response'] = json_decode((string)file_get_contents(WORK."/output"), true);
	return $result;
}

################################################################################
# Steps, in the order a browser sends them                                     #
################################################################################

$statusOk = fn($r) => ($r['status'] ?? "") === "ok";
$cards    = fn($count) => fn($r) => count($r['display_data']['cards'] ?? []) >= $count;
$isHome   = fn($r) => str_contains((string)($r['display'] ?? ""), "ca_homeTemplates");
$menu     = fn($r) => str_contains((string)($r['categories'] ?? ""), "data-category=");
$suggests = fn($r) => count($r['autocomplete'] ?? []) > 1000;
$hasStats = fn($r) => (bool)@filesize(TEMP_FILES."/statistics.json"); // this action sends no response

$home = ['action' => "get_content", 'maxPerPage' => 6, 'filter' => "", 'category' => "NONE", 'newApp' => "", 'startupDisplay' => "onlynew", 'maxHomeApps' => 6, 'mobileDevice' => "false"];
$all  = ['category' => "", 'startupDisplay' => "false"] + $home;

// name, POST, check that the step did its real work
$steps = [
	["Home: first visit, download feed",    ['action' => "force_update", 'forceFeedRefresh' => "false"], $statusOk],
	["Home: refresh feed over old one",     ['action' => "force_update", 'forceFeedRefresh' => "true"], $statusOk],
	["Home: show page",                     $home, $isHome],
	["Home: background full feed",          ['action' => "hydrateFullFeed"], $statusOk],
	["Home: category menu",                 ['action' => "get_categories"], $menu],
	["Home: search suggestions",            ['action' => "populateAutoComplete"], $suggests],
	["Home: statistics",                    ['action' => "downloadStatistics"], $hasStats],
	["Home: later visit, feed unchanged",   ['action' => "force_update", 'forceFeedRefresh' => "false"], $statusOk],
	["Home: show page again",               $home, $isHome],
	["All Apps: click, 24 per page",        ['maxPerPage' => 24] + $all, $cards(24)],
	["All Apps: scroll to page 2",          ['action' => "display_content", 'pageNumber' => 2, 'maxPerPage' => 24], $cards(24)],
	// The most getMaxPerPage() in javascript/helpers.js asks for.
	["All Apps: click, 150 per page",       ['maxPerPage' => 150] + $all, $cards(150)],
];

echo "Plugin: $pluginSource\nmemory_limit.php sets $shipped. Testing against $limit.\n\n";
$failed  = 0;
$highest = ['peak' => 0, 'name' => ""];
foreach ( $steps as $index => [$name, $post, $check] ) {
	echo "  → Testing step ".($index + 1)." of ".count($steps).": $name\n";
	echo "      check: action {$post['action']} stays within $limit, keeps that limit, and returns what the page needs\n";
	$started = microtime(true);
	$result = request($post, $limit);
	$problem = "";
	if ( str_contains((string)$result['fatal'], "Allowed memory size") ) {
		// Repeat with more memory: shows what the step needs and lets later steps run.
		$retry   = $limitBytes < ini_parse_quantity(RETRY_LIMIT) ? RETRY_LIMIT : $limit;
		$result  = request($post, $retry);
		$problem = "OUT OF MEMORY (peak shown is with a $retry limit)";
		if ( $result['fatal'] ) $problem .= ", then: {$result['fatal']}";
	} elseif ( $result['fatal'] ) {
		$problem = "FATAL: {$result['fatal']}";
	} elseif ( ini_parse_quantity($result['limit']) !== $limitBytes ) {
		$problem = "LIMIT CHANGED to {$result['limit']} during the request";
	} elseif ( ! $check($result['response']) ) {
		$problem = "UNEXPECTED RESPONSE: ".substr((string)file_get_contents(WORK."/output"), 0, 200);
	}
	if ( $problem ) $failed++;
	if ( $result['peak'] > $highest['peak'] ) $highest = ['peak' => $result['peak'], 'name' => $name];
	printf("    %s — peak %s, %d%% of the limit, %.1f seconds\n", $problem ? "✗ FAIL: $problem" : "✓ PASS", mb($result['peak']), round($result['peak'] / $limitBytes * 100), microtime(true) - $started);
}

// Small feeds would make every number above meaningless.
$templates = @unserialize((string)@file_get_contents(TEMP_FILES."/templates_new.json"), ['allowed_classes' => false]);
$count = is_array($templates) ? count($templates) : 0;
echo "  → Testing: the feed is large enough for the numbers above to mean something\n      check: at least 1000 templates\n";
if ( $count < 1000 ) {
	$failed++;
	echo "    ✗ FAIL: the feed holds only $count templates\n";
} else {
	echo "    ✓ PASS — $count templates\n";
}

echo "\nFeed: $count templates. Highest: ".mb($highest['peak'])." ({$highest['name']})\n";
echo $failed ? "FAILED: $failed\n" : "PASSED: every step fits in $limit\n";
exit($failed ? 1 : 0);
