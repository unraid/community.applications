<?php
// Run with: php tests/test_install_log_response.php
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
ob_start(); // postReturn() sends headers, so nothing may be printed before it
$dir = sys_get_temp_dir().'/ca-log-response-'.bin2hex(random_bytes(6));
mkdir("$dir/tasks", 0700, true);
file_put_contents("$dir/tasks/abc123.json", '{"id":"abc123","type":"plugins","status":"done"}');
file_put_contents("$dir/tasks/abc123.log", "completed output\n\x1e_DONE_\x1e");
define('CA_PATHS', ['tasks' => "$dir/tasks", 'installLogs' => "$dir/saved"]);
function debug($message) {}
$plugin = dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications';
require_once "$plugin/include/install_log_helpers.php";
caTestLoadFunctions('include/helpers.php', ['postReturn']);
$source = file_get_contents("$plugin/include/exec.php");
$start = strpos($source, "case 'getInstallLogStatus':");
$dispatch = 'switch ($_POST["action"]) {'.substr($source, $start, strpos($source, "case 'registerTab':", $start) - $start).'}';
function requestLog($action, $taskId = null) {
	$_POST = ['action' => $action, 'taskId' => $taskId];
	eval($GLOBALS['dispatch']);
	return json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
}
// include/get_install_log.php, with the paths of this test
$endpoint = preg_replace('/^(<\?php|require_once .*)$/m', '', file_get_contents("$plugin/include/get_install_log.php"));
function showLog($taskId) {
	$_POST = ['taskId' => $taskId];
	ob_start();
	eval($GLOBALS['endpoint']);
	return json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR)['html'];
}
try {
	eq('no log hides the button', false, requestLog('getInstallLogStatus')['exists']);
	ok('a task is saved', caSaveInstallLog('abc123'));
	eq('a saved log shows the button', true, requestLog('getInstallLogStatus')['exists']);
	eq('a log can be opened', 'completed output', showLog('abc123'));
	foreach (['../tasks/abc123', '', null, ['abc123'], 'def456'] as $id) {
		eq('a bad or unknown id opens nothing', null, showLog($id));
	}
	foreach ([[], ['Tools', 'Media'], ['saved' => true], ['script' => 'existingAction()']] as $payload) {
		$_POST = ['action' => 'unrelated'];
		postReturn($payload);
		eq('ordinary replies stay unchanged', $payload, json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR));
	}
	$GLOBALS['script'] = 'existingGlobal();';
	postReturn(['script' => 'existingAction()']);
	eq('existing script handling stays', ['script' => 'existingAction()', 'globalScript' => 'existingGlobal();'], json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR));
} finally {
	foreach (['tasks', 'saved'] as $name) {
		array_map('unlink', glob("$dir/$name/*"));
		@rmdir("$dir/$name");
	}
	rmdir($dir);
}
suite_done();
