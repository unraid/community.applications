<?php
// Copyright 2020-2026, Lime Technology; 2015-2026, Andrew Zawadzki.
// SPDX-License-Identifier: GPL-2.0-or-later

// Called by installLogs.js when a log is opened from the list.
$docroot = $docroot ?? ($_SERVER['DOCUMENT_ROOT'] ?: '/usr/local/emhttp');
require_once "$docroot/plugins/community.applications/include/paths.php";
require_once "$docroot/plugins/community.applications/include/install_log_helpers.php";

header('Content-Type: application/json');
echo json_encode(['html' => caInstallLogHtml($_POST['taskId'] ?? null)], JSON_INVALID_UTF8_SUBSTITUTE);
