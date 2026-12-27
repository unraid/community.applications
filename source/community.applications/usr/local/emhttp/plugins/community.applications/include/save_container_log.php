<?php
// Copyright 2020-2026, Lime Technology; 2015-2026, Andrew Zawadzki.
// SPDX-License-Identifier: GPL-2.0-or-later

// Called by ca_captureInstallLogs.page when a container was added or edited.
$docroot = $docroot ?? ($_SERVER['DOCUMENT_ROOT'] ?: '/usr/local/emhttp');
require_once "$docroot/plugins/community.applications/include/paths.php";
require_once "$docroot/plugins/community.applications/include/install_log_helpers.php";

$saved = caSaveContainerLog($_POST['html'] ?? null, $_POST['url'] ?? null, $_POST['name'] ?? null);
header('Content-Type: application/json');
echo json_encode(['saved' => $saved]);
