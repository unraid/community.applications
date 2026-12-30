<?php
// Copyright 2020-2026, Lime Technology; 2015-2026, Andrew Zawadzki.
// SPDX-License-Identifier: GPL-2.0-or-later

// Called by the button on the Statistics view that clears stuck tasks and pending plugins.
$docroot = $docroot ?? ($_SERVER['DOCUMENT_ROOT'] ?: '/usr/local/emhttp');
require_once "$docroot/plugins/community.applications/include/paths.php";
require_once "$docroot/plugins/community.applications/include/install_log_helpers.php";

/**
 * Take the lock of a type of task. The function of Unraid waits for as long as something stuck keeps it.
 *
 * @return resource|null
 */
function caLockTasks(string $type) {
	$lock = @fopen(task_dir() . "/.$type.lock", 'c');
	if (!$lock) return null;
	for ($try = 0; $try < 30; $try++) {
		if (flock($lock, LOCK_EX | LOCK_NB)) return $lock;
		usleep(100000);
	}
	fclose($lock);
	return null;
}

/**
 * Stop and remove every task of one type. Unraid itself only dismisses finished tasks.
 *
 * @return int How many could not be stopped. Those stay in the list.
 */
function caClearTasks(string $type): int {
	$left = 0;
	foreach (task_list() as $task) {
		if ($task['type'] !== $type) continue;
		if (in_array($task['status'], ['running', 'aborting'], true)) {
			// The process of a stuck task can be gone already.
			if (task_process_group_alive($task)) {
				task_signal_group($task, 'TERM');
				if (!task_wait_group_exit($task, 300)) {
					task_signal_group($task, 'KILL');
					if (!task_wait_group_exit($task, 200)) {
						$left++;
						continue;
					}
				}
			}
			$task = array_merge($task, ['status' => 'error', 'finished' => time(), 'abort_requested' => time()]);
			task_write($task);
		}
		// Removing a task deletes its log.
		if ($task['status'] !== 'queued') caSaveInstallLog($task['id']);
		task_delete($task['id']);
	}
	return $left;
}

// Finish this even when the page is closed.
ignore_user_abort(true);
$left = 0;
$queue = "$docroot/plugins/dynamix/include/TaskQueue.php";
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
	$locks = [];
	// Unraid before 7.4 has no tasks.
	$hasTasks = is_file($queue);
	if ($hasTasks) {
		require_once $queue;
		// A task starts and ends under the lock of its type. With all of them, nothing new starts before the end.
		foreach (TASK_TYPES as $type) $locks[$type] = caLockTasks($type);
		foreach ($locks as $type => $lock) $left += $lock ? caClearTasks($type) : 1;
	}
	foreach (glob(CA_PATHS['pluginPending'] . "*") ?: [] as $file) {
		if (is_file($file)) @unlink($file);
	}
	foreach (array_filter($locks) as $lock) task_type_unlock($lock);
	if ($hasTasks) task_publish();
}
header('Content-Type: application/json');
echo json_encode(['left' => $left]);
