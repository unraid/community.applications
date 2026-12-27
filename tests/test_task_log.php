<?php
// Run with: php tests/test_task_log.php
require_once __DIR__.'/load_functions.php';
$dir = sys_get_temp_dir().'/ca-task-log-test-'.bin2hex(random_bytes(6));
mkdir($dir);
define('CA_PATHS', ['tasks' => $dir, 'installLogs' => "$dir/saved"]);
require_once dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/install_log_helpers.php';
function same($expected, $actual, $message) {
	if ($expected !== $actual) throw new RuntimeException("$message\nexpected: ".var_export($expected, true)."\nactual:   ".var_export($actual, true));
	echo "PASS: $message\n";
}
function task(array $messages, $type = 'plugins', $status = 'done') {
	global $dir;
	file_put_contents("$dir/abc123.json", json_encode(['id' => 'abc123', 'type' => $type, 'status' => $status]));
	file_put_contents("$dir/abc123.log", implode('', array_map(function($message) { return $message."\x1e"; }, $messages)));
	array_map('unlink', glob("$dir/saved/*"));
	caSaveInstallLog('abc123');
	return caInstallLogHtml('abc123');
}
try {
	same("plugin: installing<br>plugin: downloading 100%<br>done", task(["plugin: installing\n", "x\n", "plugin: downloading 10%\r", "plugin: downloading 100%\r", "done\n", "_DONE_", ""]), 'A carriage return replaces the line before it');
	same("<b>open</b><br>caf\u{e9} <span class=\"ok\">fine</span><br>a &lt; b", task(["<b>open\n", "caf\u{e9} <span class='ok'>fine</span>\n", "a &lt; b\n"]), 'Open tags end with their line');
	if (strpos(task(["<!-- never closed\n", "next\n"]), '<br>next') === false) throw new RuntimeException('An open comment hides the lines after it');
	echo "PASS: An open comment does not hide the next line\n";
	same('', task(["_DONE_", ""]), 'A task without output is still listed, with an empty log');
	same("failed", task(["failed\n", "_ERROR_"], 'plugins', 'error'), 'A failed task keeps its output');

	// A copy made while the task runs is replaced when it ends.
	task(["first\n", "_DONE_"], 'plugins', 'running');
	same([false, true], [caSaveInstallLog('abc123'), caInstallLogPending('abc123')], 'A running task is still to be saved');
	file_put_contents("$dir/abc123.log", "first\n\x1elast\n\x1e");
	file_put_contents("$dir/abc123.json", json_encode(['id' => 'abc123', 'type' => 'plugins', 'status' => 'done', 'finished' => time() - 60]));
	same([true, false], [caSaveInstallLog('abc123'), caInstallLogPending('abc123')], 'Its end is saved');
	same('first<br>last', caInstallLogHtml('abc123'), 'With the whole log');
	same(['done'], array_column(caInstallLogTasks(), 'status'), 'And how it ended');

	// Saving waits for a task that is about to end.
	array_map('unlink', glob("$dir/saved/*"));
	file_put_contents("$dir/abc123.json", json_encode(['id' => 'abc123', 'type' => 'plugins', 'status' => 'running']));
	$ended = json_encode(['id' => 'abc123', 'type' => 'plugins', 'status' => 'done']);
	exec('(sleep 0.4; printf %s ' . escapeshellarg($ended) . ' > ' . escapeshellarg("$dir/end.tmp") . '; mv ' . escapeshellarg("$dir/end.tmp") . ' ' . escapeshellarg("$dir/abc123.json") . ') >/dev/null 2>&1 &');
	same(true, caSaveInstallLog('abc123'), 'Saving waits for the end of the task');

	// Another page saves the end while this request still has the task running, and then it is dismissed.
	array_map('unlink', glob("$dir/saved/*"));
	file_put_contents("$dir/abc123.json", json_encode(['id' => 'abc123', 'type' => 'plugins', 'status' => 'running']));
	file_put_contents("$dir/abc123.log", "half\n\x1e");
	file_put_contents("$dir/end.json", $ended);
	file_put_contents("$dir/end.log", "whole\n\x1e");
	exec('(cd ' . escapeshellarg($dir) . ' && sleep 0.4 && mv end.log saved/abc123.log && mv end.json saved/abc123.json && rm abc123.json) >/dev/null 2>&1 &');
	same(false, is_file("$dir/saved/abc123.json"), 'The other page is not first');
	same(true, caSaveInstallLog('abc123'), 'The task is saved');
	same(['whole', ['done']], [caInstallLogHtml('abc123'), array_column(caInstallLogTasks(), 'status')], 'A finished copy is never replaced by a running one');
	same([], glob("$dir/saved/*.tmp"), 'No temporary file is left');

	// The task is dismissed while its end is awaited.
	array_map('unlink', glob("$dir/saved/*"));
	file_put_contents("$dir/abc123.json", json_encode(['id' => 'abc123', 'type' => 'plugins', 'status' => 'running']));
	exec('(sleep 0.4; rm ' . escapeshellarg("$dir/abc123.json") . ') >/dev/null 2>&1 &');
	same([true, false, 1], [caSaveInstallLog('abc123'), caInstallLogPending('abc123'), count(caInstallLogTasks())], 'A dismissed task counts as saved with what there was');

	array_map('unlink', glob("$dir/saved/*"));
	$pending = [];
	foreach ([['status' => 'done', 'finished' => time() - CA_INSTALL_LOG_AGE - 60], ['status' => 'done', 'finished' => time() - 60]] as $task) {
		file_put_contents("$dir/abc123.json", json_encode($task));
		$pending[] = caInstallLogPending('abc123');
	}
	same([false, true, false, false], [...$pending, caInstallLogPending('def'), caInstallLogPending('../abc123')], 'A task that is too old or gone is not asked for again');
	task(["x\n"]);

	// The tab arrives while the task runs, before its log is saved.
	array_map('unlink', glob("$dir/saved/*"));
	rmdir("$dir/saved");
	same([true, true], [caSaveTaskTab('abc123', 'Plugins'), caSaveTaskTab('abc123', 'Docker')], 'A tab is saved');
	same([], caInstallLogTasks(), 'A tab alone is not a log');
	caSaveInstallLog('abc123');
	same(['Plugins'], array_column(caInstallLogTasks(), 'tab'), 'The log knows the tab that started it first');
	array_map('unlink', glob("$dir/saved/*.json"));
	file_put_contents("$dir/abc123.json", json_encode(['id' => 'abc123', 'type' => 'plugins', 'status' => 'done', 'finished' => time() - 60]));
	file_put_contents("$dir/saved/abc123.tab", 'Plugins');
	touch("$dir/saved/abc123.tab", time() - 7200);
	caSaveInstallLog('abc123');
	clearstatcache();
	same(filemtime("$dir/saved/abc123.json"), filemtime("$dir/saved/abc123.tab"), 'The tab lasts as long as the log');
	$bad = [];
	foreach ([['../abc', 'Docker'], [['a'], 'Docker'], ['def', '../x'], ['def', "Docker\n"], ['def', '<b>'], ['def', ''], ['def', null], ['def', ['Docker']]] as $try) $bad[] = caSaveTaskTab(...$try);
	same(array_fill(0, 8, false), $bad, 'A bad id or tab is refused');
	touch("$dir/saved/abc123.tab", time() - CA_INSTALL_LOG_AGE - 5);
	caPruneInstallLogs();
	clearstatcache();
	same(true, is_file("$dir/saved/abc123.tab"), 'An old tab stays while Unraid has its task');
	unlink("$dir/abc123.json");
	caPruneInstallLogs();
	clearstatcache();
	same(false, is_file("$dir/saved/abc123.tab"), 'An old tab is deleted');

	$start = microtime(true);
	same("partial", task(["partial\n"], 'plugins', 'running'), 'A task that never finishes still gives its output');
	if (microtime(true) - $start > 4) throw new RuntimeException('Waiting for a task must be short');

	// The messages update_container sends.
	$html = task([
		"<style>.logLine{margin:0}</style><p class='logLine'></p>",
		"<p class='logLine'></p>",
		"addLog\0<fieldset class='docker'><legend>Pulling image: app</legend><p class='logLine'></p><span id='wait-7'>Please wait </span></fieldset>",
		"show_Wait\0" . "7",
		"addToID\0aaa\0Pulling fs layer",
		"addToID\0bbb\0Pulling fs layer",
		"stop_Wait\0" . "7",
		"progress\0aaa\0 10% of 5 MB",
		"addToID\0aaa\0Downloading",
		"progress\0aaa\0 50% of 5 MB",
		"addToID\0aaa\0Downloading",
		"progress\0aaa\0 100% of 5 MB",
		"addLog\0<br><b>TOTAL DATA PULLED:</b> 5 MB",
		"<p class='logLine'></p>",
		"addLog\0<fieldset class='docker'><legend>Command execution</legend>docker run<br><span id='wait-8'>Please wait </span><p class='logLine'></p></fieldset>",
		"stop_Wait\0" . "8",
		"addLog\0The command finished successfully!",
		"_DONE_",
	], 'docker');
	same("<style>.logLine{margin:0}</style><p class='logLine'></p><p class='logLine'>"
		. "<fieldset class='docker'><legend>Pulling image: app</legend><p class='logLine'>"
		. "IMAGE ID [aaa]: Pulling fs layer 10% of 5 MB.Downloading 100% of 5 MB.<br>IMAGE ID [bbb]: Pulling fs layer.<br>"
		. "<br><b>TOTAL DATA PULLED:</b> 5 MB<br></p><span id='wait-7'></span></fieldset><br></p>"
		. "<p class='logLine'><fieldset class='docker'><legend>Command execution</legend>docker run<br><span id='wait-8'></span><p class='logLine'>"
		. "The command finished successfully!<br></p></fieldset><br></p>", $html, 'Docker output reads like the task dialog');

	foreach (['../abc123', "abc123\n", 'ABC', '', null, ['abc123'], 'def456'] as $id) {
		if (caSaveInstallLog($id) || caInstallLogHtml($id) !== null) throw new RuntimeException('Bad or unknown ids have no log');
	}
	echo "PASS: Bad and unknown task ids have no log\n";
} finally {
	array_map('unlink', array_merge(glob("$dir/saved/*"), glob("$dir/*.*")));
	@rmdir("$dir/saved");
	rmdir($dir);
}
