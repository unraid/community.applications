<?php
/* debug() writes its header through ca_plugin(), which calls debug() again. When the
   log file could not be created, the two called each other until PHP ran out of memory. */
require_once __DIR__ . "/lib.php";

$include = dirname(__DIR__) . "/source/community.applications/usr/local/emhttp/plugins/community.applications/include";
$work = sys_get_temp_dir() . "/ca-debug-" . getmypid();
mkdir($work);

// Runs in its own process, because the loop ends in a fatal error.
file_put_contents("$work/run.php", <<<'PHP'
<?php
[, $include, $log, $cache] = $argv;
require "$include/helpers.php";
$caPaths = ['logging' => $log, 'pluginAttributesCache' => $cache, 'phpErrorSettings' => "$cache.none"];
$caSettings = ['unRaidVersion' => "7.0.0"];
// An empty cache makes ca_plugin() call debug() on any machine.
file_put_contents($cache, serialize([]));
debug("first message");
debug("second message");
echo "limit=" . ini_get("memory_limit") . " finished";
PHP);

function run_debug(string $log): string {
	global $work, $include;
	$command = [PHP_BINARY, "-d", "short_open_tag=1", "-d", "memory_limit=64M", "-d", "display_errors=1", "$work/run.php", $include, $log, "$work/cache"];
	// The trace of an endless loop is over 100 MB, so keep only the end.
	return (string)shell_exec(implode(" ", array_map("escapeshellarg", $command)) . " 2>&1 | tail -c 500");
}

try {
	$log = "$work/new/logs/ca_log.txt";
	$output = run_debug($log);
	ok("debug returns when the log folder is missing", str_ends_with($output, "finished"), substr($output, -300));
	$text = (string)@file_get_contents($log);
	ok("the log folder is created and both messages are logged", str_contains($text, "first message") && str_contains($text, "second message"));
	eq("the header is written once", 1, substr_count($text, "Community Applications Version:"));

	// A regular file in the way means the folder can never be created, even as root.
	touch("$work/blocked");
	$output = run_debug("$work/blocked/ca_log.txt");
	ok("debug returns when the log folder cannot be created", str_ends_with($output, "finished"), substr($output, -300));
	ok("helpers.php sets the memory limit to 512M", str_contains($output, "limit=512M"), substr($output, -300));

	// touch() succeeds on a folder, but there is still no log file.
	mkdir("$work/folder/ca_log.txt", 0777, true);
	$output = run_debug("$work/folder/ca_log.txt");
	ok("debug returns when a folder is in place of the log file", str_ends_with($output, "finished"), substr($output, -300));

	// Without paths.php there is nowhere to log, so debug() does nothing, and leaves error reporting on.
	$code = 'require $argv[1]; debug("message"); echo error_reporting() . " finished";';
	$command = [PHP_BINARY, "-d", "short_open_tag=1", "-d", "display_errors=1", "-d", "error_reporting=-1", "-r", $code, "$include/helpers.php"];
	eq("debug returns without a PHP warning when paths.php is not loaded", "-1 finished", trim((string)shell_exec(implode(" ", array_map("escapeshellarg", $command)) . " 2>&1")));

	// The limit is raised to 512M, and a higher one or none is kept.
	foreach (["256M" => "512M", "262144K" => "512M", "268435456" => "512M", "512M" => "512M", "1G" => "1G", "1g" => "1g", "1073741824" => "1073741824", "-1" => "-1"] as $start => $expected) {
		$code = 'require $argv[1]; echo ini_get("memory_limit");';
		$command = [PHP_BINARY, "-d", "short_open_tag=1", "-d", "memory_limit=$start", "-r", $code, "$include/helpers.php"];
		eq("a memory limit of $start becomes $expected", $expected, trim((string)shell_exec(implode(" ", array_map("escapeshellarg", $command)) . " 2>&1")));
	}
} finally {
	exec("rm -rf " . escapeshellarg($work));
}
suite_done();
