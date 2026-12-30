<?php
// Run with: php tests/test_install_log.php
require_once __DIR__.'/lib.php';
$dir = sys_get_temp_dir().'/ca-install-log-test-'.bin2hex(random_bytes(6));
mkdir("$dir/tasks", 0700, true);
define('CA_PATHS', ['tasks' => "$dir/tasks", 'installLogs' => "$dir/saved"]);
function tr($text) { return $text; }
require_once dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/install_log_helpers.php';

$now = time();
function save(string $id, array $task, array $messages) {
	$tasks = CA_PATHS['tasks'];
	$task += ['id' => $id, 'type' => 'plugins', 'title' => 'Install Plugin', 'status' => 'done', 'finished' => $GLOBALS['now'] - 9000];
	file_put_contents("$tasks/$id.json", json_encode($task));
	file_put_contents("$tasks/$id.log", implode("\x1e", $messages)."\x1e");
	return caSaveInstallLog($id);
}
function failed(string $cmd, array $messages, string $status = 'done') {
	foreach (glob(CA_PATHS['installLogs'].'/f0.*') as $file) unlink($file);
	save('f0', ['cmd' => $cmd, 'status' => $status], $messages);
	foreach (caInstallLogTasks() as $task) if ($task['id'] === 'f0') return caTaskFailed($task);
}
// The callback of every task CA starts, so a new one that looks like Unraid's is noticed.
function caStartedTasks(): array {
	$page = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page');
	preg_match_all("/^\s+ca_open(?:Plugin|Docker)\(.*,'','(\w+)'[,)]/m", $page, $matches);
	return $matches[1];
}
try {
	ok('the tasks of CA are found', count(caStartedTasks()) >= 9);
	eq('nothing is saved at first', [], caInstallLogTasks());
	ok('a table without logs says so', strpos(caInstallLogTable('strval'), 'There are no install logs.') !== false);

	ok('a task is saved', save('a1', ['cmd' => 'plugin update one.plg', 'finished' => $now - 9000], ["one\n", '_DONE_']));
	eq('the json file is an exact copy', file_get_contents("$dir/tasks/a1.json"), file_get_contents("$dir/saved/a1.json"));
	eq('the log file is an exact copy', file_get_contents("$dir/tasks/a1.log"), file_get_contents("$dir/saved/a1.log"));
	save('a2', ['cmd' => 'plugin update two.plg', 'finished' => $now - 7000], ["two\n"]);
	save('a3', ['cmd' => 'plugin update three.plg', 'finished' => $now - 8000], ["three\n"]);
	save('a3', ['cmd' => 'plugin update three.plg', 'finished' => $now - 8000], ["three\n"]);
	eq('newest first, and the same task only once', ['a2', 'a3', 'a1'], array_column(caInstallLogTasks(), 'id'));

	array_map('unlink', glob("$dir/tasks/*"));
	eq('a log stays readable after Unraid deletes the task', 'two', caInstallLogHtml('a2'));

	// Age limit
	foreach (['a1' => 24 * 3600 + 60, 'a3' => 24 * 3600 - 60] as $id => $age) {
		touch("$dir/saved/$id.json", time() - $age);
		touch("$dir/saved/$id.log", time() - $age);
	}
	save('a4', ['cmd' => 'plugin remove four.plg', 'finished' => $now - 6000], ["four\n"]);
	eq('saving deletes logs older than 24 hours and keeps the rest', ['a4', 'a2', 'a3'], array_column(caInstallLogTasks(), 'id'));
	ok('both files of an old log are deleted', !glob("$dir/saved/a1.*"));

	// Unraid keeps finished tasks for a day, and every open page asks for them again.
	$age = fn($id) => time() - filemtime("$dir/saved/$id.json");
	ok('age counts from when the task finished', abs($age('a4') - 6000) < 5);
	file_put_contents("$dir/tasks/a4.log", 'changed');
	ok('asking again succeeds', caSaveInstallLog('a4'));
	clearstatcache();
	ok('asking again leaves the copy as it is', caInstallLogHtml('a4') === 'four' && abs($age('a4') - 6000) < 5);
	ok('a task that finished over 24 hours ago is not saved', !save('a5', ['cmd' => 'x', 'finished' => $now - 25 * 3600], ["x\n"]) && !glob("$dir/saved/a5.*"));
	save('a6', ['cmd' => 'VMClone', 'type' => 'vmaction', 'finished' => $now - 6500], ["<p class='logLine'></p>", "addToID\0disk\0Copying"]);
	eq('VM output does not mention images', "<p class='logLine'>disk: Copying.<br></p>", caInstallLogHtml('a6'));

	// Commands
	$url = 'https://ca.unraid.net/dl/https://raw.githubusercontent.com/x/y/main/some.app.plg';
	eq('single plugin', ['some.app'], caTaskNames("downloadPlugin plugin install $url"));
	eq('quoted by the Plugins page', ['a.b'], caTaskNames("plugin 'remove' 'a.b.plg'"));
	eq('plugin batch', ['some.app', 'two'], caTaskNames("multiplugin install $url*https://x/two.plg"));
	eq('containers', ['my app', 'plex'], caTaskNames('update_container my%20app*plex ca_docker_run_override'));
	eq('uninstall', ['plex'], caTaskNames('uninstallDocker.php plex nchan'));
	eq('language', ['lang-de_DE'], caTaskNames('language install https://x/lang-de_DE.xml'));
	eq('unknown command', [], caTaskNames('something else'));

	// Failures
	eq('Unraid reports an error', true, failed('plugin update a.plg', ["x\n"], 'error'));
	eq('a finished plugin', false, failed('plugin update a.plg', ["plugin: a.plg updated\n"]));
	$batch = 'multiplugin install https://x/a.plg*https://x/b.plg';
	eq('every plugin of a batch installed', false, failed($batch, ["plugin: a.plg installed\n", "script: b.plg executed\n"]));
	eq('one plugin of a batch did not install', true, failed($batch, ["plugin: a.plg installed\n", "plugin: run failed\n"]));
	eq('plugins removed in a batch', false, failed('multiplugin remove a.plg*b.plg', ["plugin: a.plg removed\n", "plugin: b.plg removed\n"]));
	eq('language in a batch', false, failed('multiplugin update lang-de_DE.xml', ["language: German language pack updated\n"]));
	eq('language in a batch that failed', true, failed('multiplugin update lang-de_DE.xml', ["language: bad\n"]));
	eq('a container was created', false, failed('update_container a', ["addLog\0<br><b>The command finished successfully!</b>"]));
	eq('a container was not created', true, failed('update_container a', ["addLog\0<br><b>The command failed.</b>"]));
	eq('a container has no template', true, failed('update_container a', ["addLog\0Configuration not found. Was this container created using this plugin?"]));
	eq('a container reported an error', true, failed('update_container a', ["addLog\0<span class='error'><b>Error:</b> network</span>"]));

	save('b1', ['cmd' => 'multiplugin update a.plg*b.plg'], ["plugin: a.plg updated\n"]);
	save('b2', ['cmd' => 'multiplugin update a.plg'], ["plugin: a.plg updated\n"]);
	eq('a saved log tells whether its task failed', [true, false, false, false], array_map('caSavedTaskFailed', ['b1', 'b2', 'b3', '../b1']));
	array_map('unlink', glob("$dir/{tasks,saved}/b?.*", GLOB_BRACE));

	// Where it was started
	eq('CA', 'Via Community Applications', caTaskSource(['type' => 'docker', 'plg' => '', 'func' => 'installMultiPlugins']));
	eq('Plugins page', 'Via Unraid', caTaskSource(['type' => 'plugins', 'plg' => 'a:install', 'func' => '']));
	foreach (['loadlist', 'refresh', 'ca_refresh', ''] as $func) eq("Unraid page with '$func'", 'Via Unraid', caTaskSource(['type' => 'docker', 'plg' => '', 'func' => $func]));
	foreach (['Plugins' => 'Via Plugins', 'Docker' => 'Via Docker', 'Apps' => 'Via Community Applications', '<b>' => 'Via Unraid', '' => 'Via Unraid'] as $tab => $source) {
		eq("started from '$tab'", $source, caTaskSource(['type' => 'plugins', 'plg' => 'a:install', 'func' => '', 'tab' => $tab]));
	}
	eq('CA with plugins that follow', 'Via Community Applications', caTaskSource(['type' => 'docker', 'plg' => 'caNext:multiplugin install a.plg', 'func' => 'installMultiPlugins']));
	eq('the tab counts, not the callback', 'Via Dashboard', caTaskSource(['type' => 'docker', 'plg' => '', 'func' => 'installMultiPlugins', 'tab' => 'Dashboard']));
	eq('Add Container from Apps', 'Via Apps → Docker Add Container', caTaskSource(['type' => 'container', 'cmd' => '/Apps/AddContainer?xmlTemplate=user:/UpdateContainer']));
	eq('Update Container from Apps', 'Via Apps → Docker Update Container', caTaskSource(['type' => 'container', 'cmd' => '/Apps/UpdateContainer?xmlTemplate=edit:/a.xml']));
	eq('Add Container', 'Via Docker Add Container', caTaskSource(['type' => 'container', 'cmd' => '/Docker/AddContainer?xmlTemplate=user:/Apps/a.xml']));
	eq('Update Container', 'Via Docker Update Container', caTaskSource(['type' => 'container', 'cmd' => '/Docker/UpdateContainer?xmlTemplate=edit:/a.xml']));
	foreach (caStartedTasks() as $func) eq("CA starts tasks with $func", 'Via Community Applications', caTaskSource(['type' => 'plugins', 'plg' => '', 'func' => $func]));

	// How long it took
	foreach ([[0, '<1s'], [12, '12s'], [59, '59s'], [60, '1m 0s'], [63, '1m 3s'], [3599, '59m 59s'], [3600, '1h 0m'], [7384, '2h 3m']] as [$seconds, $text]) {
		eq("$seconds seconds", $text, caTaskDuration(['type' => 'docker', 'created' => 100, 'started' => 1000, 'finished' => 1000 + $seconds]));
	}
	eq('a container form', '', caTaskDuration(['type' => 'container', 'finished' => 1000]));
	eq('a task that never ran', '', caTaskDuration(['type' => 'docker', 'started' => 0, 'finished' => 1000]));
	eq('a task without an end', '', caTaskDuration(['type' => 'docker', 'started' => 1000, 'finished' => 0]));

	// The names are not repeated below a title that has them all
	foreach ([['Installing: one, two', false], ['Installing: one (and 1 more)', true], ['Installing: ones, two', true], ['Installing 2 Plugins', true], ['Install Applications', true]] as [$title, $repeated]) {
		save('e1', ['cmd' => 'multiplugin install https://a/one.plg*https://a/two.plg*', 'title' => $title, 'finished' => $now - 500], ["x\n"]);
		$row = explode('</tr>', explode("data-task='e1'", caInstallLogTable('strval'))[1] ?? '')[0];
		ok("'$title' is listed", strpos($row, "<b>$title</b>") !== false);
		eq("names below '$title'", $repeated, strpos($row, '<br>one, two') !== false);
		foreach (glob(CA_PATHS['installLogs'].'/e1.*') as $file) unlink($file);
	}

	// Table
	save('b1', ['cmd' => 'plugin install <img src=x>.plg', 'title' => 'L&#39;app <b>', 'plg' => '<i>', 'status' => 'error', 'finished' => $now - 1000], ["x\n"]);
	$table = caInstallLogTable(fn($time) => "at $time");
	ok('names and titles are escaped', strpos($table, '<img') === false && strpos($table, 'L&#039;app &lt;b&gt;') !== false);
	ok('a failed task is marked', (bool)preg_match("/<tr class='caInstallLogRow caInstallLogFailed' data-task='b1'>.*?at ".($now - 1000).".*?Failed/", $table));
	ok('a finished task is not', (bool)preg_match("/<tr class='caInstallLogRow' data-task='a4'>.*?Finished.*?<br>four<.*?Via Unraid</", $table));
	ok('the command itself is not listed', strpos($table, 'plugin remove four.plg') === false);
	save('b2', ['cmd' => 'plugin update a.plg', 'started' => $now - 163, 'finished' => $now - 100], ["x\n"]);
	$table = caInstallLogTable(fn($time) => "at $time");
	ok('the time says how long it took', strpos($table, "<td class='caInstallLogTime'>at " . ($now - 100) . " (1m 3s)</td>") !== false);
	ok('and only the time when that is not known', strpos($table, "<td class='caInstallLogTime'>at " . ($now - 1000) . "</td>") !== false);
	eq('each row has every column', count(caInstallLogTasks()) * substr_count($table, '<th>'), substr_count($table, '<td'));
	eq('each log has one row', count(caInstallLogTasks()), substr_count($table, '<tr class='));
} finally {
	foreach (['tasks', 'saved'] as $name) {
		array_map('unlink', glob("$dir/$name/*"));
		@rmdir("$dir/$name");
	}
	rmdir($dir);
}
suite_done();
