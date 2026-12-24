<?php
/* include/memory_recovery.php: running out of memory doubles the limit, at most twice. */
require_once __DIR__ . "/lib.php";

$include = dirname(__DIR__) . "/source/community.applications/usr/local/emhttp/plugins/community.applications/include";
$work = sys_get_temp_dir() . "/ca_memory_recovery_" . getmypid();
mkdir($work);
$saved = "$work/limit.json";
register_shutdown_function(static function () use ($work, $saved) { @unlink($saved); @rmdir($work); });
const MB = 1024 ** 2;

/** Run $code in its own PHP after memory_limit.php, as exec.php does. */
function run_request(string $code, string $limit = "256M", ?string $path = null): string {
	global $include, $saved;
	$start = 'define("CA_MEMORY_OVERRIDE", $argv[2]); $_POST["action"] = "get_content"; include_once "$argv[1]/memory_limit.php"; register_shutdown_function("caRecoverFromOutOfMemory"); ';
	$command = [PHP_BINARY, "-d", "short_open_tag=1", "-d", "display_errors=0", "-d", "log_errors=0", "-d", "memory_limit=$limit", "-r", $start.$code, $include, $path ?? $saved];
	return trim((string)shell_exec(implode(" ", array_map("escapeshellarg", $command)) . " 2>/dev/null"));
}
// 64M stands in for a limit that is too low. Partial output must not reach the page.
$crash = 'ini_set("memory_limit", "64M"); ob_start(); echo "partial"; $a = []; while (true) $a[] = str_repeat("x", 100000);';
$show  = 'echo ini_get("memory_limit");';

eq("the normal limit applies when nothing is saved", "512M", run_request($show));
eq("the first out of memory error asks for a reload", '{"memoryRaised":true}', run_request($crash));
$first = json_decode(file_get_contents($saved), true);
eq("double the limit that was hit is saved", 128 * MB, $first['newLimit']);
eq("the limit that was hit is saved", 64 * MB, $first['failures'][0]['limit']);
eq("the failed action is saved", "get_content", $first['failures'][0]['action']);
ok("the PHP error is saved", str_starts_with($first['failures'][0]['error'], "Allowed memory size of 67108864 bytes"));
eq("the saved limit is applied", (string)(128 * MB), run_request($show, "64M"));

eq("an error below the saved limit does not ask for a reload", "", run_request($crash));
eq("an error below the saved limit is not counted", $first, json_decode(file_get_contents($saved), true));

$crashAgain = str_replace("64M", "128M", $crash);
eq("the second out of memory error asks for a reload", '{"memoryRaised":true}', run_request($crashAgain));
$second = json_decode(file_get_contents($saved), true);
eq("the limit is doubled again", 256 * MB, $second['newLimit']);
eq("both failures are saved", [64 * MB, 128 * MB], array_column($second['failures'], "limit"));

eq("the third out of memory error does not ask for a reload", "", run_request(str_replace("64M", "256M", $crash)));
// jQuery needs the status to treat it as a failure, and the type to parse it
unlink($saved);
file_put_contents("$work/crash.php", '<?php define("CA_MEMORY_OVERRIDE", '.var_export($saved, true).'); include '.var_export("$include/memory_limit.php", true).'; register_shutdown_function("caRecoverFromOutOfMemory"); '.$crash);
$server = proc_open([PHP_BINARY, "-d", "display_errors=0", "-d", "log_errors=0", "-S", "127.0.0.1:0", "-t", $work], [["file", "/dev/null", "r"], ["file", "/dev/null", "w"], ["pipe", "w"]], $pipes);
$address = preg_match('#http://127\.0\.0\.1:\d+#', (string)fgets($pipes[2]), $match) ? $match[0] : "";
$body = @file_get_contents("$address/crash.php", false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]));
$headers = implode("\n", $http_response_header ?? []);
proc_terminate($server);
unlink("$work/crash.php");
eq("the web server sends the reload reply", '{"memoryRaised":true}', $body);
ok("the reload reply has status 500", (bool)preg_match('#^HTTP/\S+ 500#', $headers), $headers);
ok("the reload reply is JSON", stripos($headers, "Content-Type: application/json") !== false, $headers);
file_put_contents($saved, json_encode($second));

eq("the third error leaves the saved file alone", $second, json_decode(file_get_contents($saved), true));
eq("no temporary files are left behind", [$saved], glob("$work/*"));

eq("a higher server limit is kept", "1G", run_request($show, "1G"));
eq("no limit is kept", "-1", run_request($show, "-1"));

file_put_contents($saved, json_encode(['newLimit' => 1024 * MB] + $first));
eq("a saved limit above 512M replaces it", (string)(1024 * MB), run_request($show));

file_put_contents($saved, json_encode(['build' => "another build"] + $first));
eq("a file from another build is not used", "512M", run_request($show));
ok("a file from another build is deleted", ! file_exists($saved));

foreach (["empty" => "", "not JSON" => "{", "no limits" => "[]", "text" => '"x"', "a text limit" => '{"newLimit":"9G","failures":[{"limit":1}]}', "no failures" => '{"newLimit":9,"failures":[]}', "a lower limit" => '{"newLimit":1,"failures":[{"limit":2}]}'] as $name => $content) {
	file_put_contents($saved, $content);
	eq("a damaged file is ignored: $name", "512M", run_request($show));
	eq("a damaged file still prevents a reload: $name", "", run_request($crash));
}
unlink($saved);

eq("no reload when the file cannot be written", "", run_request($crash, "256M", "$work/missing/limit.json"));
eq("other fatal errors do not ask for a reload", "", run_request('ca_no_such_function();'));
eq("a normal request is unchanged", "done", run_request('echo "done";'));
ok("neither saves a limit", ! file_exists($saved));

require_once "$include/memory_recovery.php";
foreach (["512M" => 512 * MB, "1G" => 1024 * MB, "1536M" => 1536 * MB, "1000" => 1000] as $text => $bytes) {
	eq("$bytes bytes is shown as $text", (string)$text, caFormatMemoryLimit($bytes));
}
require "$include/ca_log_paths.php";
eq("Download logs uses the same path", CA_MEMORY_OVERRIDE, $CA_LOG_PATHS['memory']);

$exec = file_get_contents("$include/exec.php");
$registered = strpos($exec, "\n".'register_shutdown_function("caRecoverFromOutOfMemory");');
ok("exec.php handles out of memory before it loads the other files", $registered !== false && $registered < strpos($exec, "require_once \"\$docroot"));

suite_done();
