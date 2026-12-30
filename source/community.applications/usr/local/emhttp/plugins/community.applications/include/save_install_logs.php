<?php
// Copyright 2020-2026, Lime Technology; 2015-2026, Andrew Zawadzki.
// SPDX-License-Identifier: GPL-2.0-or-later

// Called by ca_captureInstallLogs.page on every Unraid page, so it loads as little as possible.
$docroot = $docroot ?? ($_SERVER['DOCUMENT_ROOT'] ?: '/usr/local/emhttp');
require_once "$docroot/plugins/community.applications/include/paths.php";
require_once "$docroot/plugins/community.applications/include/install_log_helpers.php";

// A page reports its tab when it starts a task, and the tasks to save when they end.
if (isset($_POST['started'])) caSaveTaskTab($_POST['started'], $_POST['tab'] ?? null);

$saved = [];
$pending = [];
foreach (is_array($_POST['tasks'] ?? null) ? $_POST['tasks'] : [] as $id) {
	if (caSaveInstallLog($id)) $saved[] = $id;
	elseif (caInstallLogPending($id)) $pending[] = $id;
}
$result = ['saved' => $saved, 'pending' => $pending];
// CA also asks which ones failed. Docker translates its messages, so that needs the translations.
if (isset($_POST['result'])) {
	$_SERVER['REQUEST_URI'] = "docker/apps";
	$login_locale = (parse_plugin_cfg('dynamix', true)['display'] ?? [])['locale'] ?? '';
	require_once "$docroot/plugins/dynamix/include/Translations.php";
	require_once "$docroot/plugins/community.applications/include/helpers.php";
	$result['failed'] = array_values(array_filter($saved, 'caSavedTaskFailed'));
}
header('Content-Type: application/json');
echo json_encode($result);
