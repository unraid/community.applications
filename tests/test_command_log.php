<?php
// Run with: php tests/test_command_log.php
// Plugin and language commands that are run without a task, see caLogCommand().
require_once __DIR__.'/lib.php';
$dir = sys_get_temp_dir().'/ca-command-log-test-'.bin2hex(random_bytes(6));
define('CA_PATHS', ['tasks' => "$dir/tasks", 'installLogs' => "$dir/saved", 'dynamixUpdates' => "$dir/tmp", 'syslog' => "$dir/syslog"]);
$plugin = dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications';
require_once "$plugin/include/install_log_helpers.php";

const PLUGIN = '/usr/local/sbin/plugin';
const URL = 'https://example.com/a/some.app.plg';

function clear() { foreach (['saved', 'tasks', 'tmp', 'links'] as $name) array_map('unlink', glob($GLOBALS['dir']."/$name/*")); }
/** Pretend that a process runs, since some seconds ago. The server started 1000 seconds ago. */
function process(int $pid, int $parent, int $session, array $args, string $name = 'php', int $ago = 0) {
	$path = "{$GLOBALS['dir']}/proc/$pid";
	@mkdir($path, 0700, true);
	file_put_contents("{$GLOBALS['dir']}/proc/uptime", "1000.00 3000.00\n");
	$start = (1000 - $ago) * 100;
	file_put_contents("$path/stat", "$pid ($name) S $parent $session $session 0 -1 4194304 1 0 0 0 1 2 0 0 20 0 1 0 $start 1000 200 1 1\n");
	file_put_contents("$path/cmdline", implode("\0", $args)."\0");
}
/** Run the hook the way Unraid does, below a command that process 200 started 65 seconds ago. */
function hook(array $command, array $args, $taskId = false, int $session = 200) {
	process(300, 200, $session, array_merge(['/usr/bin/php', '-q'], $command), 'php', 65);
	process(400, 300, $session, ['sh', '-c', "'/hooks/CA_postHook' plugin"], 'sh');
	process(500, 400, $session, array_merge(['/bin/bash', '/hooks/CA_postHook'], $args), 'bash');
	process(600, 500, $session, array_merge(['/usr/bin/php', '/scripts/logCommand'], $args));
	return caLogCommand($args, caProcessChain(600, "{$GLOBALS['dir']}/proc"), $taskId, "{$GLOBALS['dir']}/links");
}
/** Pretend that Unraid made the link of an installed plugin, some seconds ago. */
function installed(int $ago) {
	$link = "{$GLOBALS['dir']}/links/some.app.plg";
	@unlink($link);
	file_put_contents($link, '');
	touch($link, time() - $ago);
}
function task(string $id, string $status, int $session) {
	file_put_contents("{$GLOBALS['dir']}/tasks/$id.json", json_encode(['id' => $id, 'status' => $status, 'session' => $session]));
}
/** The only saved log. */
function saved() {
	$tasks = caInstallLogTasks();
	return count($tasks) === 1 ? $tasks[0] : null;
}

try {
	mkdir("$dir/tasks", 0700, true);
	foreach (['saved', 'tmp', 'links'] as $name) mkdir("$dir/$name", 0700, true);
	process(1, 0, 1, ['init'], 'init');
	process(100, 1, 100, ['sshd: root@pts/0'], 'sshd');
	process(200, 100, 200, ['-bash'], 'a (b) c');

	eq('the parents of a process are found, without init', [200, 100], array_column(caProcessChain(200, "$dir/proc"), 'pid'));
	process(200, 100, 200, ['-bash'], 'a (b) c', 90);
	$process = caProcess(200, "$dir/proc");
	eq('a name with brackets does not shift the fields', [100, 200], [$process['parent'], $process['session']]);
	ok('the start is a time of day', abs(time() - 90 - $process['started']) <= 1);
	eq('a process that is gone', null, caProcess(999, "$dir/proc"));

	// An update from a terminal
	$command = [PLUGIN, 'update', 'some.app.plg'];
	$args = ['plugin', 'update', 'some.app.plg', ''];
	installed(0);
	ok('an update is logged', hook($command, $args));
	$task = saved();
	eq('it finished', ['plugins', 'done', 'plugin update some.app.plg'], [$task['type'], $task['status'], $task['cmd']]);
	ok('its id works like a task id', caValidTaskId($task['id']));
	ok('it lasted as long as the command', in_array(caTaskDuration($task), ['1m 5s', '1m 6s'], true));
	eq('it did not fail', false, caTaskFailed($task));
	$html = caInstallLogHtml($task['id']);
	ok('the log names the command', strpos($html, 'Command: plugin update some.app.plg<br>') !== false);
	ok('what started it is unknown', strpos($html, 'Started by: Unknown') !== false);
	ok('the parents of the command are not in the log', strpos($html, 'bash') === false && strpos($html, 'sshd') === false);
	$table = caInstallLogTable('strval');
	ok('the table shows the action, the name and the source', (bool)preg_match('~Finished.*<b>Update Plugin</b><br>some\.app<.*Not started as a task<~', $table));
	hook($command, $args);
	eq('the same command run again is another log', 2, count(caInstallLogTasks()));

	// Tasks
	clear();
	task('abc123', 'running', 200);
	eq('a command in a running task is not logged', false, hook($command, $args, 'abc123'));
	task('abc123', 'aborting', 200);
	eq('nor in one that is being aborted', false, hook($command, $args, 'abc123'));
	eq('so there is no log', [], glob("$dir/saved/*"));
	task('abc123', 'running', 777);
	eq('a service left by a task that still runs is not in its session', true, hook($command, $args, 'abc123'));
	task('abc123', 'done', 200);
	eq('a task that ended does not count', true, hook($command, $args, 'abc123'));
	unlink("$dir/tasks/abc123.json");
	eq('neither does one that Unraid no longer has', true, hook($command, $args, 'abc123'));
	eq('nor an invalid ID', true, hook($command, $args, '../abc'));

	// How it ended. $link is how many seconds ago the link was made, or null without a link.
	$run = function(array $words, ?int $link, string ...$error) {
		array_map('unlink', array_merge(glob($GLOBALS['dir'].'/saved/*'), glob($GLOBALS['dir'].'/links/*')));
		if ($link !== null) installed($link);
		hook($words, array_merge([basename($words[0]), $words[1], trim(basename($words[2]))], $error));
		return saved()['status'];
	};
	eq('a new plugin', 'done', $run([PLUGIN, 'install', URL], 0, ''));
	eq('its address is in the command', 'plugin install '.URL, saved()['cmd']);
	eq('a version that is already installed is refused', 'error', $run([PLUGIN, 'install', URL], 500, ''));
	ok('and the log says why it can be', strpos(caInstallLogHtml(saved()['id']), 'Unraid did not carry it out.') !== false);
	eq('an update that is refused', 'error', $run([PLUGIN, 'update', 'some.app.plg'], 500, ''));
	eq('a new plugin that is refused has no link', 'error', $run([PLUGIN, 'install', URL], null, ''));
	foreach (['min', 'max', 'Unraid'] as $name) {
		eq("a refusal with a leftover error about $name", 'error', $run([PLUGIN, 'install', URL], 500, "$name attribute not present"));
		$html = caInstallLogHtml(saved()['id']);
		ok("the log explains it without that error", strpos($html, 'Unraid did not carry it out.') !== false && strpos($html, 'Error:') === false);
	}
	$run([PLUGIN, 'install', URL], 500, 'version attribute not present');
	ok('an attribute that has to be there is a real error', strpos(caInstallLogHtml(saved()['id']), 'Error: version attribute not present') !== false);
	file_put_contents("$dir/tmp/some.app.plg", '<PLUGIN name="some.app" min="99.0" noInstall="true"/>');
	eq('one from an address that only runs a script has none either', 'unknown', $run([PLUGIN, 'install', URL], null, ''));
	ok('it is not listed as finished or failed', strpos(caInstallLogTable('strval'), '> Unknown<') !== false);
	eq('nor one from a file', 'unknown', $run([PLUGIN, 'install', "$dir/tmp/some.app.plg"], null, ''));
	file_put_contents("$dir/tmp/some.app.plg", '<PLUGIN name="some.app" noInstall="true"/>');
	eq('without a min it did run, or there would be an error', 'done', $run([PLUGIN, 'install', URL], null, ''));
	eq('and with that error it did not', 'error', $run([PLUGIN, 'install', URL], null, 'min attribute not present'));
	file_put_contents("$dir/tmp/some.app.plg", '<PLUGIN name="some.app"><CHANGES>- noInstall = true</CHANGES></PLUGIN>');
	eq('that word in the change log does not count', 'error', $run([PLUGIN, 'install', URL], null, ''));
	eq('an address with the end of a Windows line', 'done', $run([PLUGIN, 'install', URL."\r"], 0, ''));
	eq('that is not in the command', 'plugin install '.URL, saved()['cmd']);
	clear();
	installed(0);
	hook([PLUGIN, 'install', '/mnt/My Files/some.app.plg'], ['plugin', 'install', 'some.app.plg', '']);
	ok('a path with a space has the right name', strpos(caInstallLogTable('strval'), '<b>Install Plugin</b><br>some.app<') !== false);
	$run([PLUGIN, 'install', URL], 0, '');
	$file = glob("$dir/saved/*.json")[0];
	file_put_contents($file, json_encode(array_diff_key(json_decode(file_get_contents($file), true), ['name' => 1])));
	ok('without a saved name the command gives it', strpos(caInstallLogTable('strval'), '<b>Install Plugin</b><br>some.app<') !== false);
	eq('a removed plugin', 'done', $run([PLUGIN, 'remove', 'some.app.plg'], null, ''));
	eq('a failed download', 'error', $run([PLUGIN, 'install', URL], 500, 'bad <b>file</b>'));
	ok('its error is in the log, as text', strpos(caInstallLogHtml(saved()['id']), 'Error: bad &lt;b&gt;file&lt;/b&gt;') !== false);
	$run([PLUGIN, 'remove', 'some.app.plg', 'nchan'], null, '');
	eq('nchan is not part of the command', 'plugin remove some.app.plg', saved()['cmd']);
	eq('a language', 'done', $run(['/usr/local/sbin/language', 'install', 'https://example.com/lang-de_DE.xml'], null));
	ok('it is named as a language', strpos(caInstallLogTable('strval'), '<b>Install Language Pack</b><br>lang-de_DE<') !== false);
	$run(['/usr/local/sbin/language', 'remove', 'de_DE'], null, 'not', 'found');
	ok('an error of a language is whole again', strpos(caInstallLogHtml(saved()['id']), 'Error: not found') !== false);

	// What is not logged
	clear();
	eq('a check', false, hook([PLUGIN, 'check', 'some.app.plg'], ['plugin', 'check', 'some.app.plg', '']));
	eq('a hook that no command runs', false, hook(['/bin/other'], $args));
	eq('nothing was saved for those', [], glob("$dir/saved/*"));

	// Unraid installs every plugin again when the server starts
	process(100, 1, 100, ['/bin/bash', '/etc/rc.d/rc.local'], 'rc.local');
	eq('an installation when the server starts is logged', 'done', $run([PLUGIN, 'install', '/boot/config/plugins/some.app.plg'], 0, ''));
	ok('its source is Boot', strpos(caInstallLogTable('strval'), "<td class='caInstallLogSource'>Boot</td>") !== false);
	ok('its log says so too', strpos(caInstallLogHtml(saved()['id']), 'Started by: Boot') !== false);
	foreach ([['/usr/bin/vim', '/etc/rc.d/rc.local'], ['/bin/bash', '/etc/rc.d/rc.local.old']] as $other) {
		process(100, 1, 100, $other, 'other');
		$run([PLUGIN, 'install', '/boot/config/plugins/some.app.plg'], 0, '');
		eq('it does not have that source below '.implode(' ', $other), 'Not started as a task', caTaskSource(saved()));
	}
	clear();

	// The command can hold anything
	hook([PLUGIN, 'install', '/a/<script>x()</script>.plg'], ['plugin', 'install', 'x.plg', '']);
	$html = caInstallLogHtml(saved()['id']);
	ok('it is shown as text', strpos($html, '<script') === false && strpos($html, '&lt;script&gt;x()') !== false);

	eq('the links are looked up where Unraid makes them', '/var/log/plugins', (new ReflectionFunction('caLogCommand'))->getParameters()[3]->getDefaultValue());

	// CA_postHook, with a script in the place of logCommand that writes down its arguments
	$root = "$dir/emhttp";
	$ca = "$root/plugins/community.applications";
	foreach (["$ca/scripts", "$ca/include", "$root/plugins/dynamix/include"] as $folder) mkdir($folder, 0700, true);
	$copy = function(string $from, string $to) use ($plugin, $root, $dir) {
		file_put_contents($to, str_replace(['/usr/local/emhttp', '/tmp/community.applications'], [$root, "$dir/ca"], file_get_contents("$plugin/$from")));
	};
	$copy('pluginPreAndPostScripts/CA_postHook', "$dir/hook");
	file_put_contents("$ca/scripts/logCommand", "#!/bin/bash\nprintf '%s|' \"\$@\" > '$dir/called'\n");
	chmod("$ca/scripts/logCommand", 0700);
	$called = function(string ...$args) use ($dir) {
		@unlink("$dir/called");
		exec('bash '.escapeshellarg("$dir/hook").' '.implode(' ', array_map('escapeshellarg', $args)), $output, $code);
		return [$code, (string)@file_get_contents("$dir/called")];
	};
	eq('Unraid without tasks logs nothing', [0, ''], $called('plugin', 'install', 'a.plg', ''));
	touch("$root/plugins/dynamix/include/TaskQueue.php");
	foreach (['install', 'update', 'remove'] as $method) {
		eq("CA_postHook logs $method, with every argument", [0, "plugin|$method|a b.plg|an error|"], $called('plugin', $method, 'a b.plg', 'an error'));
	}
	eq('CA_postHook does not log a check', [0, ''], $called('plugin', 'check', 'a.plg', ''));

	// What a plugin printed at the start of the server is in the syslog
	$syslog = function(string $lines, string $file = 'syslog') use ($dir) {
		file_put_contents("$dir/$file", preg_replace('/^(?=.)/m', 'Dec  9 07:13:56 my-server ', $lines));
	};
	$boot = fn(string $name = 'some.app.plg', string $status = 'done') => caBootOutput(['command' => 'plugin', 'action' => 'install', 'name' => $name, 'boot' => true, 'status' => $status]);
	$task = ['id' => '6b33a4083fcde', 'type' => 'plugins', 'command' => 'plugin', 'action' => 'install', 'cmd' => 'plugin install /boot/config/plugins/some.app.plg', 'name' => 'some.app.plg', 'boot' => true, 'status' => 'done', 'started' => 1, 'finished' => 1];
	$save = function(array $task) {
		file_put_contents(CA_PATHS['installLogs']."/{$task['id']}.json", json_encode($task));
		file_put_contents(CA_PATHS['installLogs']."/{$task['id']}.log", CA_NO_COMMAND_OUTPUT."\n\x1e\n\x1eStarted by: Boot\n\x1e");
	};
	$save($task);
	eq('without a syslog there is no output', [], $boot());
	ok('and the log stays as it is', strpos(caInstallLogHtml($task['id']), CA_NO_COMMAND_OUTPUT) !== false);
	$some = "rc.local: plugin: installing: some.app.plg\nrc.local: Executing hook script: CA_preHook\nkernel: something else\nrc.local: a <b>bold</b> line\nrc.local: \nrc.local: plugin: downloading: x ... 1%#015plugin: downloading: x ... done#015\nrc.local: plugin: some.app.plg installed\nrc.local: Executing hook script: CA_postHook\n";
	$other = "rc.local: plugin: installing: other.plg\nrc.local: of the other\nrc.local: plugin: other.plg installed\nrc.local: Executing hook script: CA_postHook\n";
	$printed = ['plugin: installing: some.app.plg', 'Executing hook script: CA_preHook', 'a <b>bold</b> line', '', 'plugin: downloading: x ... done', 'plugin: some.app.plg installed'];
	$syslog($other.$some.str_replace('other', 'another', $other));
	eq('only the lines of that plugin are taken, from start to end', $printed, $boot());
	eq('a plugin that is not in it has none', [], $boot('app.plg'));
	eq('nor has a command of a language', [], caBootOutput(['command' => 'language'] + $task));
	eq('or a removal', [], caBootOutput(['action' => 'remove'] + $task));
	$html = caInstallLogHtml($task['id']);
	ok('it is in the log, as text', strpos($html, 'a &lt;b&gt;bold&lt;/b&gt; line') !== false && strpos($html, 'Started by: Boot') !== false);
	ok('which no longer says that there is none', strpos($html, CA_NO_COMMAND_OUTPUT) === false);
	$save(['boot' => false] + $task);
	ok('one that was not run at the start of the server does not get it', strpos(caInstallLogHtml($task['id']), 'bold') === false);
	$syslog(str_replace("rc.local: plugin: some.app.plg installed\nrc.local: Executing hook script: CA_postHook\n", '', $some).$other);
	eq('without its end nothing is shown, and nothing of the plugin after it', [[], [], []], [$boot(), $boot('some.app.plg', 'error'), $boot('some.app.plg', 'unknown')]);
	$syslog(str_replace("rc.local: plugin: some.app.plg installed", $other."rc.local: plugin: failed after all", $some));
	$failed = array_merge(array_slice($printed, 0, 5), ['plugin: installing: other.plg', 'of the other', 'plugin: other.plg installed', 'Executing hook script: CA_postHook', 'plugin: failed after all']);
	eq('one that installs another and then fails ends at its own hook', $failed, $boot('some.app.plg', 'error'));
	$syslog(str_replace('plugin: some.app.plg installed', 'script: some.app.plg executed', $some));
	eq('a plugin that is only a script ends when it was executed', 'script: some.app.plg executed', array_slice($boot(), -1)[0] ?? '');
	eq('also when it is not known how it ended, as with a minimum version', 'script: some.app.plg executed', array_slice($boot('some.app.plg', 'unknown'), -1)[0] ?? '');
	$syslog("rc.local: plugin: installing: some.app.plg\nrc.local: language: downloading: de.xml ...#015language: downloading: de.xml ... done\nrc.local: plugin: some.app.plg installed\n");
	eq('the progress of a language is one step too', 'language: downloading: de.xml ... done', $boot()[1] ?? '');
	$syslog("rc.local: plugin: installing: some.app.plg\nrc.local: plugin: updating: old.plg\n"."rc.local: plugin: installing: some.app.plg\nrc.local: plugin: bad file\nrc.local: Executing hook script: CA_postHook\n");
	eq('a new start does not wait for hooks of the one before', ['plugin: installing: some.app.plg', 'plugin: bad file'], $boot('some.app.plg', 'error'));
	$syslog("rc.local: plugin: installing: some.app.plg\nrc.local: plugin: bad file\nrc.local: Executing hook script: CA_postHook\n".$other);
	eq('one that failed ends at the hook', ['plugin: installing: some.app.plg', 'plugin: bad file'], $boot('some.app.plg', 'error'));
	eq('also when it is not known how it ended', ['plugin: installing: some.app.plg', 'plugin: bad file'], $boot('some.app.plg', 'unknown'));
	eq('but that is not shown for one that worked', [], $boot());
	$again = "rc.local: plugin: installing: some.app.plg\nrc.local: plugin: not re-installing same plugin\nrc.local: Executing hook script: CA_postHook\n";
	foreach (['before' => $again.$some, 'after' => $some.$again] as $when => $lines) {
		$syslog($lines);
		eq("a refusal $when it is not mixed up with it", [$printed, ['plugin: installing: some.app.plg', 'plugin: not re-installing same plugin']], [$boot(), $boot('some.app.plg', 'error')]);
	}
	$syslog($some.str_replace('bold', 'last', $some));
	eq('the last one is used', 'a <b>last</b> line', $boot()[2] ?? '');
	$syslog("rc.local: plugin: installing: some.app.plg\nrc.local: Fixes #0154 and #015 too\nrc.local: plugin: some.app.plg installed\n");
	eq('a text that looks like a carriage return stays', 'Fixes #0154 and #015 too', $boot()[1] ?? '');
	file_put_contents("$dir/syslog", preg_replace('/^(?=.)/m', '2026-12-09T07:13:56.123456-05:00 my-server ', $some));
	eq('a syslog with full dates works too', $printed, $boot());
	$syslog("rc.local: plugin: installing: some.app.plg\nrc.local: half\n");
	eq('one without an end is not shown', [], $boot());
	[$first, $second] = [substr($some, 0, strpos($some, 'kernel')), substr($some, strpos($some, 'kernel'))];
	$syslog($first, 'syslog.1');
	$syslog($second.$other);
	eq('it is found in a syslog that was rotated half way', $printed, $boot());
	rename("$dir/syslog.1", "$dir/syslog.2");
	rename("$dir/syslog", "$dir/syslog.1");
	$syslog($other);
	eq('or twice', $printed, $boot());
	$syslog($first."rc.local: in the middle\n", 'syslog.2');
	$syslog("rc.local: also in the middle\n", 'syslog.1');
	$syslog($second.$other);
	eq('or that is in all three', count($printed) + 2, count($boot()));
	unlink("$dir/syslog.1");
	eq('but not when the one in the middle is gone', [], $boot());
	unlink("$dir/syslog.2");
	$syslog($second.$other);
	eq('and is not shown when the start of it is gone', [], $boot());
	$syslog(str_replace('kernel: something else', "rc.local: language: installing language pack\nrc.local: Executing hook script: CA_postHook", $some));
	eq('one that installs a language goes on after the hook of that', 'plugin: some.app.plg installed', array_slice($boot(), -1)[0] ?? '');
	foreach (['language: installing language pack', 'language: removing language pack: de_DE', 'plugin: removing: old.plg', 'plugin: updating: old.plg', 'plugin: checking: old.plg'] as $inside) {
		$syslog("rc.local: plugin: installing: some.app.plg\nrc.local: $inside\nrc.local: Executing hook script: CA_postHook\nrc.local: plugin: bad file\nrc.local: Executing hook script: CA_postHook\n");
		eq("also one that fails after: $inside", 'plugin: bad file', array_slice($boot('some.app.plg', 'error'), -1)[0] ?? '');
	}
	unlink("$dir/syslog");
	clear();

	// Nothing that goes wrong with the log may reach the command
	$script = function(string $body) use ($ca) {
		file_put_contents("$ca/scripts/logCommand", "#!/bin/bash\n$body\n");
		chmod("$ca/scripts/logCommand", 0700);
	};
	$lines = "Clearing Community Applications plugin cache";
	$output = function() use ($dir) {
		$start = microtime(true);
		// Its input stays open the whole time
		$process = proc_open(['bash', "$dir/hook", 'plugin', 'install', 'a.plg', ''], [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes);
		$text = trim(stream_get_contents($pipes[1]));
		fclose($pipes[0]);
		$code = proc_close($process);
		return [$code, $text, microtime(true) - $start < 4];
	};
	$script('echo noise; echo noise >&2; exit 255');
	eq('a log that crashes', [0, $lines, true], $output());
	$script('cat');
	eq('a log that waits for input gets none, and does not take until the time limit', [0, $lines, true], $output());
	$script('kill -SEGV $$');
	eq('a log that is killed', [0, $lines, true], $output());
	file_put_contents("$dir/hook", str_replace('timeout -k 1 5 ', 'timeout -k 1 1 ', file_get_contents("$dir/hook"), $limits));
	eq('the hook has a time limit', 1, $limits);
	$script('trap "" TERM; while :; do sleep 0.1; done');
	eq('a log that hangs and cannot be stopped nicely', [0, $lines, true], $output());
	unlink("$ca/scripts/logCommand");
	eq('a log that is not there', [0, $lines, true], $output());

	// logCommand, with functions in the place of the real ones that print what they get
	$copy('scripts/logCommand', "$dir/logCommand");
	touch("$ca/include/paths.php");
	file_put_contents("$ca/include/install_log_helpers.php", '<?php
		function caProcessChain($pid) { return $pid === getmypid() ? "own" : "other"; }
		function caLogCommand($args, $chain, $task) { echo json_encode([$args, $chain, $task]); }');
	eq('logCommand passes on the arguments, its own process and the task', [['plugin', 'install', 'a.plg', ''], 'own', 'abc123'],
		json_decode((string)shell_exec('NCHAN_TASK=abc123 '.escapeshellarg(PHP_BINARY).' '.escapeshellarg("$dir/logCommand")." plugin install a.plg ''"), true));

	$run = function(string $helpers) use ($ca, $dir) {
		file_put_contents("$ca/include/install_log_helpers.php", $helpers);
		exec(escapeshellarg(PHP_BINARY).' -d display_errors=1 '.escapeshellarg("$dir/logCommand").' plugin install a.plg "" 2>&1', $text, $code);
		return [$code, trim(implode("\n", $text))];
	};
	$chain = '<?php function caProcessChain($pid) { return []; } function caLogCommand($args, $chain, $task) ';
	eq('an exception is caught', [0, ''], $run($chain.'{ throw new RuntimeException("x"); }'));
	eq('so is an error of PHP', [0, ''], $run($chain.'{ return missing_function(); }'));
	eq('and a file that is damaged', [0, ''], $run('<?php function ('));

	// The installer links the hooks
	$installer = simplexml_load_file(dirname(__DIR__).'/plugins/community.applications.plg', null, LIBXML_NOENT);
	$script = '';
	foreach ($installer->FILE as $file) {
		if ((string)$file['Method'] !== 'remove' && preg_match('/^# Link the hooks.*?^done$/ms', str_replace("\r", '', (string)$file->INLINE), $match)) $script = $match[0];
	}
	ok('the installer has a script for the links', $script !== '');
	$manager = "$dir/dynamix.plugin.manager";
	$link = fn() => exec('bash -c '.escapeshellarg(str_replace('/usr/local/emhttp/plugins/dynamix.plugin.manager', $manager, $script)).' 2>&1');
	eq('without the folders of the hooks nothing happens', ['', false], [$link(), file_exists($manager)]);
	mkdir("$manager/pre-hooks", 0700, true);
	mkdir("$manager/post-hooks", 0700, true);
	$link();
	foreach (['pre', 'post'] as $stage) {
		eq("the $stage hook is linked", "/usr/local/emhttp/plugins/community.applications/pluginPreAndPostScripts/CA_{$stage}Hook", readlink("$manager/$stage-hooks/CA_{$stage}Hook"));
	}
	unlink("$manager/pre-hooks/CA_preHook");
	symlink('/somewhere/else', "$manager/pre-hooks/CA_preHook");
	eq('a link that exists is left as it is', ['', '/somewhere/else'], [$link(), readlink("$manager/pre-hooks/CA_preHook")]);
	unlink("$manager/pre-hooks/CA_preHook");
	chmod("$manager/pre-hooks", 0500);
	eq('a link that cannot be made says nothing', '', $link());
	chmod("$manager/pre-hooks", 0700);
	ok('the hook can run the script', is_executable("$plugin/scripts/logCommand"));
} finally {
	clear();
	exec('rm -rf '.escapeshellarg($dir));
}
suite_done();
