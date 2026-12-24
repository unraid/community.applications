<?php
/* include/memory_limit.php raises PHP's memory limit to 512M and keeps a higher one. */
require_once __DIR__ . "/lib.php";

$include = dirname(__DIR__) . "/source/community.applications/usr/local/emhttp/plugins/community.applications/include";

/** Start PHP with the given limit, run $code, and return what it prints. */
function run_with_limit(string $limit, string $code): string {
	global $include;
	$command = [PHP_BINARY, "-d", "short_open_tag=1", "-d", "memory_limit=$limit", "-r", $code, $include];
	return trim((string)shell_exec(implode(" ", array_map("escapeshellarg", $command)) . " 2>&1"));
}

$file = 'include_once "$argv[1]/memory_limit.php"; echo ini_get("memory_limit");';
foreach (["256M" => "512M", "262144K" => "512M", "268435456" => "512M", "511M" => "512M", "512M" => "512M", "1G" => "1G", "1g" => "1g", "1073741824" => "1073741824", "-1" => "-1"] as $start => $expected) {
	eq("a memory limit of $start becomes $expected", $expected, run_with_limit((string)$start, $file));
}

// These need an Unraid server to run, so check that the limit comes before their other files.
foreach (["exec.php", "helpers.php"] as $name) {
	$source = file_get_contents("$include/$name");
	preg_match('/^\h*(?:include|require)(?:_once)?\b.*$/m', $source, $first);
	ok("$name loads memory_limit.php once, before anything else", str_starts_with($first[0] ?? "", 'include_once __DIR__ . "/memory_limit.php";'), $first[0] ?? "no include found");
	ok("$name does not set a limit of its own", ! preg_match('/ini_set\s*\(\s*.memory_limit/', $source));
}

suite_done();
