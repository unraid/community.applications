<?php
// Copyright 2020-2026, Lime Technology; 2015-2026, Andrew Zawadzki.
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Install Logs, for Unraid 7.4 and newer.
 *
 * Unraid keeps every task as <id>.json (what ran and how it ended) and <id>.log (its
 * output), and deletes both when the task is dismissed. ca_captureInstallLogs.page runs on
 * every page and has the two files copied when a task ends. The Install Logs dialog
 * lists those copies.
 *
 * Add Container and Update Container are not tasks. ca_captureInstallLogs.page sends
 * their output, which is saved as <id>.html next to a <id>.json like a task's.
 *
 * Unraid does not record where a task was started, so that page also reports the tab when
 * it starts one. That is saved as <id>.tab, on its own because the task is still running.
 *
 * The plugin and language commands can also be run without a task, such as from a terminal or
 * a script. CA_postHook logs those, see caLogCommand(). The output of the ones at the start of the
 * server comes from the syslog, see caBootOutput().
 */

/** Seconds a saved log is kept. */
const CA_INSTALL_LOG_AGE = 24 * 3600;

/** The first line of the log of a command that was run without a task. */
const CA_NO_COMMAND_OUTPUT = "This was not started as a task of Unraid, so its output could not be saved.";

/** Same ID rules as Unraid's task endpoint. */
function caValidTaskId($id): bool {
	return is_string($id) && preg_match('/^[a-f0-9]+$/D', $id) === 1;
}

/** Delete the saved logs that are too old. */
function caPruneInstallLogs(): void {
	foreach (glob(CA_PATHS['installLogs'] . "/*.{json,log,html,tab,tmp}", GLOB_BRACE) ?: [] as $file) {
		if (time() - (int)@filemtime($file) <= CA_INSTALL_LOG_AGE) continue;
		// A tab is as old as the start of its task, whose log may still have to be saved.
		if (substr($file, -4) === '.tab' && is_file(CA_PATHS['tasks'] . "/" . basename($file, '.tab') . ".json")) continue;
		@unlink($file);
	}
}

/**
 * Copy a finished task's two files, and delete the copies that are too old.
 *
 * The page asks for this when it sees the task end, which can be just before Unraid
 * marks it finished, so wait a moment for that. The task can be dismissed meanwhile,
 * so keep the last copy that could be read.
 */
function caSaveInstallLog($id): bool {
	$dir = CA_PATHS['installLogs'];
	caPruneInstallLogs();
	if (!caValidTaskId($id)) return false;
	// Every open page asks for the same task, so a finished copy is left as it is.
	if (caTaskEnded("$dir/$id.json")) return true;
	$path = CA_PATHS['tasks'] . "/$id";
	$json = null;
	$log = "";
	for ($attempt = 0; $attempt < 20; $attempt++) {
		if ($attempt) usleep(100000);
		$read = (string)@file_get_contents("$path.json");
		$task = json_decode($read, true);
		if (!is_array($task)) break;
		$json = $read;
		$file = @fopen("$path.log", 'rb');
		if ($file !== false) {
			if (flock($file, LOCK_SH)) $log = (string)stream_get_contents($file);
			fclose($file); // Closing also releases the lock.
		}
		if (in_array($task['status'] ?? '', ['done', 'error'], true)) break;
	}
	if ($json === null) return false;
	// Unraid also keeps finished tasks for a day. Age counts from when the task finished.
	$finished = (int)(json_decode($json, true)['finished'] ?? 0) ?: time();
	if (time() - $finished > CA_INSTALL_LOG_AGE) return false;
	if (!is_dir($dir)) @mkdir($dir, 0700, true);
	// Another page may have saved the end of this task while this request still had it running,
	// so look again and write under a lock. It is released when the function returns.
	$lock = @fopen("$dir/lock", 'c');
	if ($lock !== false) flock($lock, LOCK_EX);
	if (caTaskEnded("$dir/$id.json")) return true;
	// The list goes by the json file, so that one is written last.
	$saved = caReplaceFile("$dir/$id.log", $log, $finished) && caReplaceFile("$dir/$id.json", $json, $finished);
	// The tab was saved when the task started. It has to last as long as the log.
	if (is_file("$dir/$id.tab")) @touch("$dir/$id.tab", $finished);
	// A task that still runs is only saved so far, see caInstallLogPending(). One that was
	// dismissed meanwhile has nothing more to give.
	return $saved && (caTaskEnded("$dir/$id.json") || !is_file("$path.json"));
}

/** Write a file with the given time in one step, so nobody reads half of it. */
function caReplaceFile(string $file, string $text, int $time): bool {
	$new = dirname($file) . "/" . uniqid("", true) . ".tmp";
	if (@file_put_contents($new, $text) === strlen($text) && @touch($new, $time) && @rename($new, $file)) return true;
	@unlink($new);
	return false;
}

/** Whether a task's json file says that it ended. */
function caTaskEnded(string $file): bool {
	return in_array(json_decode((string)@file_get_contents($file), true)['status'] ?? '', ['done', 'error'], true);
}

/** Whether a task still has to be saved: Unraid has it, it is not too old, and there is no copy of how it ended. */
function caInstallLogPending($id): bool {
	if (!caValidTaskId($id) || caTaskEnded(CA_PATHS['installLogs'] . "/$id.json")) return false;
	$task = json_decode((string)@file_get_contents(CA_PATHS['tasks'] . "/$id.json"), true);
	if (!is_array($task)) return false;
	$finished = (int)($task['finished'] ?? 0);
	return !$finished || time() - $finished <= CA_INSTALL_LOG_AGE;
}

/** The name of a tab of Unraid, or empty when it is not one. */
function caValidTab($tab): string {
	return is_string($tab) && preg_match('/^[A-Za-z0-9_-]{1,40}$/D', $tab) === 1 ? $tab : "";
}

/** Remember the tab a task was started from. */
function caSaveTaskTab($id, $tab): bool {
	if (!caValidTaskId($id) || caValidTab($tab) === "") return false;
	$dir = CA_PATHS['installLogs'];
	if (!is_dir($dir)) @mkdir($dir, 0700, true);
	// Starting a task that is already running gives the same task, so the first tab stays.
	if (is_file("$dir/$id.tab")) return true;
	return @file_put_contents("$dir/$id.tab", $tab, LOCK_EX) === strlen($tab);
}

/**
 * Save the output of a container being added or edited.
 *
 * The address of that page tells which of the two it was: its template is "edit:" for an
 * existing container, and "default:" or "user:" for a new one.
 */
function caSaveContainerLog($html, $url, $name): bool {
	caPruneInstallLogs();
	if (!is_string($html) || $html === "" || !is_string($url)) return false;
	[$path, $query] = array_pad(explode('?', $url, 2), 2, "");
	$page = basename($path);
	if (!in_array($page, ['AddContainer', 'UpdateContainer'], true)) return false;
	parse_str($query, $args);
	[$source, $template] = array_pad(explode(':', is_string($args['xmlTemplate'] ?? null) ? $args['xmlTemplate'] : "", 2), 2, "");
	$edit = $page === 'UpdateContainer' || $source === 'edit';
	if (!is_string($name) || $name === "") $name = preg_replace('/^my-|\.xml$/', '', basename($template));
	$dir = CA_PATHS['installLogs'];
	if (!is_dir($dir)) @mkdir($dir, 0700, true);
	$id = uniqid();
	$json = json_encode([
		'id' => $id,
		'type' => 'container',
		'action' => $edit ? 'edit' : 'install',
		'title' => $edit ? 'Edit Container' : 'Install Container',
		'name' => $name,
		'template' => $template,
		'cmd' => rawurldecode($url),
		'status' => 'done',
		'finished' => time(),
	], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
	// The list goes by the json file, so that one is written last.
	return @file_put_contents("$dir/$id.html", $html, LOCK_EX) === strlen($html)
		&& @file_put_contents("$dir/$id.json", $json, LOCK_EX) === strlen($json);
}

/** A running process: its parent, session, start time and arguments. Null when there is no such process. */
function caProcess(int $pid, string $proc = '/proc'): ?array {
	$stat = (string)@file_get_contents("$proc/$pid/stat");
	// The name of the process comes first and can hold spaces and brackets.
	$end = strrpos($stat, ')');
	if ($end === false) return null;
	$fields = explode(' ', trim(substr($stat, $end + 1)));
	if (count($fields) < 20) return null;
	// The start is in hundredths of a second since the server started.
	$booted = microtime(true) - (float)@file_get_contents("$proc/uptime");
	return [
		'pid' => $pid,
		'parent' => (int)$fields[1],
		'session' => (int)$fields[3],
		'started' => (int)($booted + $fields[19] / 100),
		'args' => explode("\0", rtrim((string)@file_get_contents("$proc/$pid/cmdline"), "\0")),
	];
}

/** A process and everything that started it, nearest first and without init. */
function caProcessChain(int $pid, string $proc = '/proc'): array {
	$chain = [];
	while ($pid > 1 && count($chain) < 50 && ($process = caProcess($pid, $proc))) {
		$chain[] = $process;
		$pid = $process['parent'];
	}
	return $chain;
}

/**
 * Whether a process belongs to the running task with this ID.
 *
 * Unraid gives a task its ID in NCHAN_TASK and a session of its own. The ID alone is not
 * enough: a service that was started by a task keeps it long after that task ended, and so
 * does everything the service runs.
 */
function caInTask($id, int $session): bool {
	if (!caValidTaskId($id)) return false;
	$task = json_decode((string)@file_get_contents(CA_PATHS['tasks'] . "/$id.json"), true);
	return is_array($task) && in_array($task['status'] ?? '', ['running', 'aborting'], true) && (int)($task['session'] ?? 0) === $session;
}

/**
 * How an install or update of a plugin ended, when Unraid gave the hook no error: done, error or unknown.
 *
 * Unraid also gives no error when it refuses a plugin, such as a version that is already installed.
 * Only when it is carried out, Unraid makes the link of the plugin again. A plugin with noInstall
 * only runs a script and never gets a link. When it has no min, Unraid has an error left from looking
 * for that and gives it to the hook with any refusal, so then no error means that it ran.
 */
function caCommandResult(string $method, string $name, string $source, int $started, string $links): string {
	$link = @lstat("$links/$name");
	if ($link && $link['mtime'] >= $started) return 'done';
	if ($method !== 'install') return 'error';
	$file = preg_match('#^https?://#', $source) ? CA_PATHS['dynamixUpdates'] . "/$name" : $source;
	$errors = libxml_use_internal_errors(true);
	$xml = is_file($file) ? @simplexml_load_file($file) : false;
	libxml_clear_errors();
	libxml_use_internal_errors($errors);
	if (!$xml || !(string)$xml['noInstall']) return 'error';
	return isset($xml['min']) ? 'unknown' : 'done';
}

/**
 * Log a plugin or language command that was run without a task.
 *
 * That includes the plugins Unraid installs again when the server starts, from CA itself on:
 * the ones before it are installed when there is no hook yet.
 *
 * Unraid runs the hook at the end of such a command. A hook cannot see the output of the
 * command, so the log tells what ran and how it ended. The parents of the command do not
 * reliably tell what really started it, so the log does not name them. Only the start of the
 * server is certain: rc.local installs the plugins then, and ends when that is done.
 *
 * $args are those of the hook: plugin or language, the method, the name and an error.
 */
function caLogCommand(array $args, array $chain, $taskId, string $links = '/var/log/plugins'): bool {
	[$type, $method] = array_pad($args, 2, '');
	if (!in_array($type, ['plugin', 'language'], true) || !in_array($method, ['install', 'update', 'remove'], true)) return false;
	if (!$chain || caInTask($taskId, $chain[0]['session'])) return false;
	$command = null;
	foreach ($chain as $process) {
		// The hook has these arguments too, but only the command has them after its own path.
		foreach ($process['args'] as $at => $arg) {
			if (strpos($arg, '/') === false || basename($arg) !== $type || ($process['args'][$at + 1] ?? '') !== $method) continue;
			$command = $process;
			$words = array_slice($process['args'], $at + 1);
			break 2;
		}
	}
	if (!$command) return false;
	if (end($words) === 'nchan') array_pop($words);
	// Unraid drops these too, such as the end of a line in a script that was written on Windows.
	$words = preg_replace('/[\x00-\x1F]/', '', $words);
	// The name as Unraid uses it. The argument can be an address or a path.
	$name = basename((string)($args[2] ?? ''));

	// The language command does not quote the error, so it can be more than one argument.
	$error = trim(implode(' ', array_slice($args, 3)));
	// When Unraid refuses a plugin, the error can be left from looking for an optional attribute.
	$leftover = $type === 'plugin' && preg_match('/^(min|max|Unraid) attribute not present$/', $error) === 1;
	if ($leftover) $error = '';
	if ($leftover || $error !== '') $status = 'error';
	elseif ($type === 'plugin' && $method !== 'remove') $status = caCommandResult($method, $name, $words[1] ?? '', $command['started'], $links);
	else $status = 'done';
	$boot = false;
	foreach ($chain as $process) {
		// Only when it runs as a script, not when it is open in an editor
		if (basename($process['args'][0]) === 'bash' && ($process['args'][1] ?? '') === '/etc/rc.d/rc.local') $boot = true;
	}
	$cmd = "$type " . implode(' ', $words);
	$lines = [CA_NO_COMMAND_OUTPUT, "Command: $cmd", "Started by: " . ($boot ? "Boot" : "Unknown")];
	if ($error !== '') $lines[] = "Error: $error";
	elseif ($status === 'error') $lines[] = "Unraid did not carry it out. The same or a newer version can be installed already, a plugin to update may not be installed, or it is not for this version of Unraid.";

	if ($status === 'unknown') $lines[] = "This only runs a script, and Unraid does not tell whether it did.";

	caPruneInstallLogs();
	$dir = CA_PATHS['installLogs'];
	if (!is_dir($dir)) @mkdir($dir, 0700, true);
	$id = uniqid();
	$log = implode("\n\x1e", array_map(fn($line) => htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE), $lines));
	$json = json_encode([
		'id' => $id,
		'type' => 'plugins',
		'command' => $type,
		'action' => $method,
		'cmd' => $cmd,
		'name' => $name,
		'boot' => $boot,
		'status' => $status,
		'started' => $command['started'],
		'finished' => time(),
	], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
	// The list goes by the json file, so that one is written last.
	return caReplaceFile("$dir/$id.log", $log, time()) && caReplaceFile("$dir/$id.json", $json, time());
}

/**
 * What a plugin printed when it was installed at the start of the server, from the syslog.
 * Empty when it is not there, or not whole.
 *
 * Unraid only writes it there after the command and its hooks are done, so CA_postHook cannot
 * save it. It is looked up when the log is opened.
 *
 * One that worked ends where it says that it is installed. One that failed never says that, so it
 * ends at its CA_postHook. A plugin can be run twice, so only a run that ended like this one counts.
 */
function caBootOutput(array $task): array {
	$name = (string)($task['name'] ?? '');
	if (($task['command'] ?? '') !== 'plugin' || ($task['action'] ?? '') !== 'install' || $name === '') return [];
	$status = $task['status'] ?? '';
	$output = [];
	$lines = null; // Since the start of this plugin, or null outside of it
	$inner = 0;    // How many commands that it runs itself still have to get to their CA_postHook
	// The syslog can be rotated. The older files have a number, and the oldest has the highest.
	foreach (['.9', '.8', '.7', '.6', '.5', '.4', '.3', '.2', '.1', ''] as $number) {
		$path = CA_PATHS['syslog'] . $number;
		$file = is_file($path) ? @fopen($path, 'rb') : false;
		if (!$file) {
			$lines = null; // What was started before it is not whole
			continue;
		}
		while (($line = fgets($file)) !== false) {
			if (!preg_match('/^(?:\w{3} +\d+ [\d:]+|\S+) \S+ rc\.local: (.*)$/', rtrim($line, "\r\n"), $match)) continue;
			if ($match[1] === "plugin: installing: $name") {
				$lines = [];
				$inner = 0;
			} elseif (preg_match('/^(?:plugin|language): (?:installing|updating|removing|checking)(?:: | language pack(?::|$))/', $match[1])) {
				$inner++;
			}
			if ($lines === null) continue;
			if ($status !== 'done' && $match[1] === 'Executing hook script: CA_postHook' && --$inner < 0) {
				$output = $lines;
				$lines = null;
				continue;
			}
			// The syslog has #015 for a carriage return. A download has one after each step of its
			// progress, and only the last step matters.
			$text = preg_replace('/(?:#015)+$/', '', $match[1]);
			$lines[] = preg_replace('/^(?:plugin|language): downloading: .*#015/', '', $text);
			if (in_array($match[1], ["plugin: $name installed", "script: $name executed"], true)) {
				if ($status !== 'error') $output = $lines;
				$lines = null;
			}
		}
		fclose($file);
	}
	return $output;
}

/** What a command that was run without a task did, or empty for anything else. */
function caCommandTitle(array $task): string {
	$titles = [
		'plugin install' => tr("Install Plugin"),
		'plugin update' => tr("Update Plugin"),
		'plugin remove' => tr("Uninstall Plugin"),
		'language install' => tr("Install Language Pack"),
		'language update' => tr("Update Language Pack"),
		'language remove' => tr("Remove Language Pack"),
	];
	return $titles[($task['command'] ?? '') . " " . ($task['action'] ?? '')] ?? "";
}

/** The saved tasks, newest first. */
function caInstallLogTasks(): array {
	$tasks = [];
	foreach (glob(CA_PATHS['installLogs'] . "/*.json") ?: [] as $file) {
		$task = json_decode((string)@file_get_contents($file), true);
		if (!is_array($task)) continue;
		$task['id'] = basename($file, '.json');
		$task['tab'] = caValidTab(@file_get_contents(preg_replace('/json$/', 'tab', $file)));
		$task['time'] = (int)($task['finished'] ?? 0) ?: (int)@filemtime($file);
		$tasks[] = $task;
	}
	usort($tasks, function($a, $b) {
		return ($b['time'] <=> $a['time']) ?: strcmp($b['id'], $a['id']);
	});
	return $tasks;
}

/** The messages in a saved log, without the ones that only mark its end. */
function caInstallLogMessages(string $id): array {
	$log = (string)@file_get_contents(CA_PATHS['installLogs'] . "/$id.log");
	return array_values(array_filter(explode("\x1e", $log), function($message) {
		return !in_array($message, ['', '_DONE_', '_ERROR_'], true);
	}));
}

/** A saved log as HTML, empty when the task had no output, or null when there is no such log. */
function caInstallLogHtml($id): ?string {
	if (!caValidTaskId($id)) return null;
	$task = json_decode((string)@file_get_contents(CA_PATHS['installLogs'] . "/$id.json"), true);
	if (!is_array($task)) return null;
	if (($task['type'] ?? '') === 'container') return caContainerLogHtml($id);
	$messages = caInstallLogMessages($id);
	if (!empty($task['boot']) && ($output = caBootOutput($task))) {
		$messages = array_filter($messages, fn($message) => rtrim($message) !== CA_NO_COMMAND_OUTPUT);
		$messages = array_merge($messages, ["\n", "\n"], array_map(fn($line) => htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE) . "\n", $output));
	}
	return ($task['type'] ?? '') === 'plugins' ? caPluginLogHtml($messages) : caDockerLogHtml($messages, ($task['type'] ?? '') === 'docker');
}

/**
 * The output of a saved container page, marked up like the log of a container task.
 * It came from a browser, so only the tags of a log are kept, without their attributes.
 */
function caContainerLogHtml(string $id): string {
	$html = (string)@file_get_contents(CA_PATHS['installLogs'] . "/$id.html");
	$html = preg_replace('/^.*<body[^>]*>/s', '', $html);
	if (trim($html) === "") return "";
	$errors = libxml_use_internal_errors(true);
	$doc = new DOMDocument();
	$loaded = $doc->loadHTML('<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>');
	libxml_clear_errors();
	libxml_use_internal_errors($errors);
	$body = $loaded ? $doc->getElementsByTagName('body')->item(0) : null;
	return $body ? caCleanLogNodes($body) : htmlspecialchars($html);
}

/** The children of a node as HTML, with nothing but plain log markup. */
function caCleanLogNodes(DOMNode $parent): string {
	$html = "";
	foreach ($parent->childNodes as $node) {
		if ($node instanceof DOMText) {
			// Line breaks are tags here. The popup would show the ones between the tags too.
			$html .= htmlspecialchars(str_replace(["\r", "\n"], "", $node->nodeValue));
			continue;
		}
		if (!$node instanceof DOMElement) continue;
		$tag = strtolower($node->nodeName);
		if (in_array($tag, ['script', 'style', 'link', 'button', 'iframe', 'object', 'template'], true)) continue;
		if ($tag === 'br') {
			$html .= "<br>";
			continue;
		}
		$content = caCleanLogNodes($node);
		$classes = preg_split('/\s+/', $node->getAttribute('class'));
		if (!in_array($tag, ['fieldset', 'legend', 'p', 'b', 'span'], true)) $html .= $content;
		elseif ($content === "") continue;
		elseif ($tag === 'fieldset') $html .= "<fieldset class='docker'>$content</fieldset>";
		elseif ($tag === 'p') $html .= "<p class='logLine'>$content</p>";
		elseif ($tag === 'span') $html .= in_array('error', $classes, true) ? "<span class='error'>$content</span>" : $content;
		else $html .= "<$tag>$content</$tag>";
	}
	return $html;
}

/** The files, addresses or containers a task's command works on. */
function caTaskTargets(string $cmd): array {
	// The Plugins page puts quotes around its arguments.
	$words = preg_split('/\s+/', trim(str_replace(["'", '"'], '', $cmd)));
	$script = basename(array_shift($words));
	if ($script === 'downloadPlugin') $script = array_shift($words);
	if (in_array($script, ['plugin', 'multiplugin', 'language'], true)) {
		$words = array_slice($words, 1, 1); // After install, update or remove
	} elseif ($script === 'update_container') {
		$words = [rawurldecode($words[0] ?? '')];
	} elseif ($script === 'uninstallDocker.php') {
		$words = array_diff($words, ['nchan']);
	} else {
		return [];
	}
	return array_values(array_filter(explode('*', implode('*', $words)), 'strlen'));
}

/** Names to show for those. */
function caTaskNames(string $cmd): array {
	return array_map(function($target) {
		return preg_replace('/\.(plg|xml)$/', '', basename($target));
	}, caTaskTargets($cmd));
}

/** Whether the output of creating containers mentions a failure. */
function caContainerOutputFailed(string $output): bool {
	if (preg_match('/<span class=[\'"]error[\'"]>/', $output)) return true;
	foreach (['The command failed', 'Configuration not found'] as $text) {
		if (strpos($output, $text) !== false || strpos($output, tr($text)) !== false) return true;
	}
	return false;
}

/**
 * Whether something in the task failed.
 *
 * Unraid calls a batch done even when one of its plugins did not install or a container
 * was not created, so those are found in the output.
 */
function caTaskFailed(array $task): bool {
	if (($task['status'] ?? '') === 'error') return true;
	if (($task['type'] ?? '') === 'container') {
		return caContainerOutputFailed((string)@file_get_contents(CA_PATHS['installLogs'] . "/{$task['id']}.html"));
	}
	$cmd = (string)($task['cmd'] ?? '');
	$output = implode("\n", caInstallLogMessages($task['id']));
	if (preg_match('/^multiplugin (install|update|remove) /', $cmd)) {
		$languages = 0;
		foreach (caTaskTargets($cmd) as $target) {
			$name = preg_quote(basename($target), '/');
			if (substr($target, -4) !== '.plg') $languages++;
			elseif (!preg_match("/^(plugin: $name (installed|updated|downloaded|removed)|script: $name executed)\s*$/m", $output)) return true;
		}
		return preg_match_all('/^language: .* language pack (installed|updated|removed)\s*$/m', $output) < $languages;
	}
	return strpos($cmd, 'update_container ') === 0 && caContainerOutputFailed($output);
}

/** The same for a saved log. */
function caSavedTaskFailed($id): bool {
	$task = caValidTaskId($id) ? json_decode((string)@file_get_contents(CA_PATHS['installLogs'] . "/$id.json"), true) : null;
	return is_array($task) && caTaskFailed(['id' => $id] + $task);
}

/**
 * Where a task was started.
 *
 * That is the tab that was reported when it started. Without one, only the tasks of CA can be
 * told apart: CA gives them a callback of its own and no plugin name, or the plugins that follow
 * after caNext, while the pages of
 * Unraid use loadlist, refresh or ca_refresh, or no callback.
 */
function caTaskSource(array $task): string {
	if (($task['type'] ?? '') === 'container') {
		// The address of the form starts with the tab it was opened from.
		$path = explode('?', (string)($task['cmd'] ?? ''), 2)[0];
		$form = basename($path) === 'UpdateContainer' ? tr("Docker Update Container") : tr("Docker Add Container");
		return tr("Via") . " " . (strpos($path, '/Apps/') === 0 ? tr("Apps") . " → " : "") . $form;
	}
	if (caCommandTitle($task) !== "") return !empty($task['boot']) ? tr("Boot") : tr("Not started as a task");
	$tab = caValidTab($task['tab'] ?? '');
	if ($tab !== "" && $tab !== 'Apps') return tr("Via") . " " . tr($tab);
	if ($tab === 'Apps') return tr("Via Community Applications");
	$func = (string)($task['func'] ?? '');
	$ca = preg_match('/^(caNext:|$)/D', (string)($task['plg'] ?? '')) && !in_array($func, ['', 'loadlist', 'refresh', 'ca_refresh'], true);
	return $ca ? tr("Via Community Applications") : tr("Via Unraid");
}

/**
 * How long a task ran, such as "1m 3s". Time spent waiting for another task does not count.
 * Empty when that is not known: Add Container and Update Container only have the time they ended.
 */
function caTaskDuration(array $task): string {
	$started = (int)($task['started'] ?? 0);
	$finished = (int)($task['finished'] ?? 0);
	if (($task['type'] ?? '') === 'container' || $started <= 0 || $finished < $started) return "";
	$seconds = $finished - $started;
	if ($seconds < 1) return "<1s"; // Unraid keeps whole seconds
	if ($seconds < 60) return "{$seconds}s";
	if ($seconds < 3600) return intdiv($seconds, 60) . "m " . $seconds % 60 . "s";
	return intdiv($seconds, 3600) . "h " . intdiv($seconds % 3600, 60) . "m";
}

/** The table of saved logs. A click on a row opens its log, see installLogs.js. */
function caInstallLogTable(callable $formatTime): string {
	$rows = "";
	foreach (caInstallLogTasks() as $task) {
		$cmd = (string)($task['cmd'] ?? '');
		if (caTaskFailed($task)) {
			$result = "<span class='caInstallLogResult caInstallLogBad'><i class='fa fa-warning fa-fw'></i> " . tr("Failed") . "</span>";
			$class = "caInstallLogRow caInstallLogFailed";
		} elseif (($task['status'] ?? '') === 'done') {
			$result = "<span class='caInstallLogResult caInstallLogGood'><i class='fa fa-check fa-fw'></i> " . tr("Finished") . "</span>";
			$class = "caInstallLogRow";
		} else {
			$result = "<span class='caInstallLogResult'><i class='fa fa-question fa-fw'></i> " . tr("Unknown") . "</span>";
			$class = "caInstallLogRow";
		}
		if (($task['type'] ?? '') === 'container') {
			$title = ($task['action'] ?? '') === 'edit' ? tr("Edit Container") : tr("Install Container");
			$names = [(string)($task['name'] ?? '')];
		} else {
			$title = caCommandTitle($task) ?: (string)($task['title'] ?? '');
			// A command without a task has the name from Unraid, because its path can hold spaces.
			$name = isset($task['command']) ? preg_replace('/\.(plg|xml)$/', '', (string)($task['name'] ?? '')) : '';
			$names = $name !== '' ? [$name] : caTaskNames($cmd);
			// The tasks of CA have the names in their title.
			if (!array_diff($names, preg_split('/,? /', $title))) $names = [];
		}
		// Titles come from translations, which hold quotes as entities.
		$title = htmlspecialchars(html_entity_decode($title, ENT_QUOTES));
		$duration = caTaskDuration($task);
		$names = htmlspecialchars(implode(", ", $names));
		$rows .= "<tr class='$class' data-task='{$task['id']}'>"
			. "<td class='caInstallLogTime'>" . htmlspecialchars($formatTime($task['time']) . ($duration === "" ? "" : " ($duration)")) . "</td>"
			. "<td>$result</td>"
			. "<td class='caInstallLogAction'><b>$title</b>" . ($names === "" ? "" : "<br>$names") . "</td>"
			. "<td class='caInstallLogSource'>" . htmlspecialchars(html_entity_decode(caTaskSource($task), ENT_QUOTES)) . "</td></tr>";
	}
	if ($rows === "") return "<div class='caInstallLogDialog'>" . tr("There are no install logs.") . "</div>";
	return "<div class='caInstallLogDialog'><table class='caInstallLogList'><thead><tr>"
		. "<th>" . tr("Time") . "</th><th>" . tr("Result") . "</th><th>" . tr("Action") . "</th><th>" . tr("Source") . "</th>"
		. "</tr></thead><tbody>$rows</tbody></table>"
		. "<div class='caInstallLogView caInstallLogHidden'><div class='caInstallLogOutput' data-empty=\"" . htmlspecialchars(tr("This task had no output."), ENT_QUOTES, 'UTF-8', false) . "\" data-failed=\"" . htmlspecialchars(tr("The log could not be loaded."), ENT_QUOTES, 'UTF-8', false) . "\"></div></div></div>";
}

/** Plugin output is one line per message. A message ending in a carriage return replaces the line before it. */
function caPluginLogHtml(array $messages): string {
	$lines = [];
	foreach ($messages as $message) {
		if (substr($message, -1) === "\r") array_pop($lines);
		$lines[] = caCloseHtmlTags(substr($message, -1) === "\r" || substr($message, -1) === "\n" ? substr($message, 0, -1) : $message);
	}
	return implode("<br>", $lines);
}

/** Close the tags a line of plugin output leaves open, so they cannot affect the rest of the log. */
function caCloseHtmlTags(string $line): string {
	if (strpos($line, "<") === false) return $line;
	$errors = libxml_use_internal_errors(true);
	$doc = new DOMDocument();
	$loaded = $doc->loadHTML('<?xml encoding="utf-8"?><html><body><div>' . $line . '</div></body></html>');
	libxml_clear_errors();
	libxml_use_internal_errors($errors);
	$body = $loaded ? $doc->getElementsByTagName('body')->item(0) : null;
	if (!$body) return htmlspecialchars($line);
	$html = "";
	foreach ($body->childNodes as $index => $node) {
		foreach ($index === 0 ? $node->childNodes : [$node] as $child) $html .= $doc->saveHTML($child);
	}
	return $html;
}

/**
 * Docker messages are commands split by NUL. Text goes at the end of the last logLine
 * element, so $parts holds everything before that point and $after what follows it.
 * An image layer is one part that later messages update. VM tasks use the same messages
 * without images, so $images is false for them.
 */
function caDockerLogHtml(array $messages, bool $images = true): string {
	$parts = [];
	$after = "";
	$layers = [];
	$add = function(string $html) use (&$parts, &$after) {
		if (preg_match('/^.*<[^>]*class=[\'"]logLine[\'"][^>]*>/s', $html, $match)) {
			$after = substr($html, strlen($match[0])) . $after;
			$html = $match[0];
		}
		$parts[] = $html;
	};
	foreach ($messages as $message) {
		$data = explode("\0", $message);
		$id = $data[1] ?? "";
		$text = $data[2] ?? "";
		switch ($data[0]) {
			case 'addLog':
				$add($id . "<br>");
				break;
			case 'addToID':
				if (!isset($layers[$id])) {
					$layers[$id] = count($parts);
					$parts[] = ['id' => $id, 'steps' => []];
				}
				$steps = &$parts[$layers[$id]]['steps'];
				if (!$steps || end($steps)['text'] !== $text) $steps[] = ['text' => $text, 'progress' => ""];
				unset($steps);
				break;
			case 'progress':
				if (isset($layers[$id])) {
					$steps = &$parts[$layers[$id]]['steps'];
					$steps[count($steps) - 1]['progress'] = $text;
					unset($steps);
				}
				break;
			case 'show_Wait':
				break;
			case 'stop_Wait':
				$wait = '/(<span id=[\'"]wait-' . preg_quote($id, '/') . '[\'"]>)[^<]*/';
				$after = preg_replace($wait, '$1', $after);
				foreach ($parts as &$part) {
					if (is_string($part)) $part = preg_replace($wait, '$1', $part);
				}
				unset($part);
				break;
			default:
				$parts[] = $after;
				$after = "";
				$layers = [];
				$add($data[0]);
				break;
		}
	}
	$html = "";
	foreach ($parts as $part) {
		if (is_string($part)) {
			$html .= $part;
			continue;
		}
		$html .= ($images ? "IMAGE ID [" . htmlspecialchars($part['id']) . "]" : htmlspecialchars($part['id'])) . ": ";
		foreach ($part['steps'] as $step) $html .= $step['text'] . htmlspecialchars($step['progress']) . ".";
		$html .= "<br>";
	}
	return $html . $after;
}
