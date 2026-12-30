<?php
// Copyright 2020-2026, Lime Technology; 2015-2026, Andrew Zawadzki.
// SPDX-License-Identifier: GPL-2.0-or-later

// Called by tasks.js to cancel a task that waits for another one.
// The abort of Unraid would also stop a task that started a moment ago. Starting a task needs
// the lock of its type, so while this has that lock a waiting task cannot start.
$docroot = $docroot ?? ($_SERVER['DOCUMENT_ROOT'] ?: '/usr/local/emhttp');
$queue = "$docroot/plugins/dynamix/include/TaskQueue.php";
$canceled = false;
if (is_file($queue)) {
	require_once $queue;
	$id = $_POST['id'] ?? '';
	$task = task_read($id);
	$lock = $task ? task_type_lock($task['type']) : false;
	if ($lock) {
		$task = task_read($id);
		$canceled = $task && $task['status'] === 'queued';
		if ($canceled) task_delete($id);
		task_type_unlock($lock);
		if ($canceled) task_publish();
	}
}
header('Content-Type: application/json');
echo json_encode(['canceled' => $canceled]);
