<?php
// Run with: php tests/test_container_log.php
require_once __DIR__.'/lib.php';
$dir = sys_get_temp_dir().'/ca-container-log-test-'.bin2hex(random_bytes(6));
define('CA_PATHS', ['tasks' => "$dir/tasks", 'installLogs' => "$dir/saved"]);
function tr($text) { return $text === 'The command failed' ? 'Der Befehl ist fehlgeschlagen' : $text; }
require_once dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/install_log_helpers.php';

function clear() { array_map('unlink', glob($GLOBALS['dir'].'/saved/*')); }
function saved($html, $url, $name = 'plex') {
	clear();
	return caSaveContainerLog($html, $url, $name) ? caInstallLogTasks()[0] : null;
}
try {
	$page = '<html><head><style>.logLine{color:red}</style></head><body><p class="logLine">docker run "x" &amp; y</p></body></html>';
	$task = saved($page, '/Apps/AddContainer?xmlTemplate=default:/tmp/some%20app.xml');
	eq('a new container is an install', ['install', 'container', 'done', 'plex'], [$task['action'], $task['type'], $task['status'], $task['name']]);
	eq('the command is the readable address', '/Apps/AddContainer?xmlTemplate=default:/tmp/some app.xml', $task['cmd']);
	eq('the template is kept', '/tmp/some app.xml', $task['template']);
	ok('the id works like a task id', caValidTaskId($task['id']));
	eq('the page is saved as it is', $page, file_get_contents("$dir/saved/{$task['id']}.html"));

	eq('a whole page from before opens too', "<p class='logLine'>docker run \"x\" &amp; y</p>", str_replace('&quot;', '"', caInstallLogHtml($task['id'])));

	$show = fn($html) => caInstallLogHtml(saved($html, '/Docker/AddContainer')['id']);
	$log = $show('<div id="content"><p class="logLine" id="logBody"></p></div>' . "\n\n"
		. '<p class="logLine" id="logBody"><fieldset style="margin-top:1px;" class="CMD"><legend>Pulling image: café</legend><p class="logLine" id="logBody"><span id="aaa">IMAGE ID [aaa]: <span class="content">Pull complete</span><span class="aaa_progress"> 100%</span>. </span><br><b>TOTAL</b> 5 MB<br><span class="error x">bad</span></p><span id="wait5"></span></fieldset><br></p>' . "\n");
	ok('it is marked up like a task', strpos($log, "<fieldset class='docker'><legend>Pulling image: caf\u{e9}</legend><p class='logLine'>IMAGE ID [aaa]: Pull complete 100%. <br><b>TOTAL</b> 5 MB<br><span class='error'>bad</span></p></fieldset>") !== false);
	ok('no ids, styles, empty lines or line breaks are left', !preg_match("/ id=| style=|\n|<p class='logLine'><\/p>/", $log));
	$log = $show('<p class="logLine caButton" onclick="x()">a &lt;script&gt;b&lt;/script&gt;</p><script>evil()</script><img src=x onerror=evil()><a href="javascript:evil()">link</a><iframe srcdoc="x"></iframe><svg onload=evil()></svg>');
	eq('nothing in it can run', "<p class='logLine'>a &lt;script&gt;b&lt;/script&gt;</p>link", $log);
	eq('an empty page has no output', '', $show(' '));

	eq('reinstall from a saved template', 'install', saved($page, '/Apps/AddContainer?xmlTemplate=user:/boot/my-a.xml')['action']);
	eq('a blank form', 'install', saved($page, '/Docker/AddContainer')['action']);
	eq('edit', 'edit', saved($page, '/Docker/UpdateContainer?xmlTemplate=edit:/boot/my-a.xml')['action']);
	eq('edit on the add page', 'edit', saved($page, '/Apps/AddContainer?xmlTemplate=edit:/boot/my-a.xml')['action']);
	eq('without a name the template gives it', 'my app', saved($page, '/Docker/UpdateContainer?xmlTemplate=edit:/boot/my-my%20app.xml', '')['name']);

	foreach ([[null, '/Docker/AddContainer'], ['', '/Docker/AddContainer'], [['x'], '/Docker/AddContainer'], [$page, null], [$page, '/Docker'], [$page, '/Docker/AddContainer/x']] as $bad) {
		eq('bad input is not saved', null, saved(...$bad));
	}

	$url = '/Docker/UpdateContainer?xmlTemplate=edit:/boot/my-a.xml';
	$failed = fn($text) => caTaskFailed(saved("<html>$text</html>", $url));
	eq('a container that was created', false, $failed('<b>The command finished successfully!</b>'));
	eq('a failed command', true, $failed('<b>The command failed.</b>'));
	eq('a failed command in another language', true, $failed('<b>Der Befehl ist fehlgeschlagen.</b>'));
	eq('a failed pull', true, $failed('<span class="error"><b>Error:</b> no such image</span>'));

	saved("<html>The command failed.</html>", $url, '<img src=x>');
	$table = caInstallLogTable('strval');
	ok('the table names the action and marks the failure', (bool)preg_match("/<tr class='caInstallLogRow caInstallLogFailed'.*?Failed.*?<b>Edit Container<\/b><br>&lt;img src=x&gt;</", $table));

	foreach (glob("$dir/saved/*") as $file) touch($file, time() - CA_INSTALL_LOG_AGE - 60);
	caSaveInstallLog(null);
	eq('old container logs are deleted', [], glob("$dir/saved/*"));
} finally {
	clear();
	@rmdir("$dir/saved");
	@rmdir($dir);
}
suite_done();
