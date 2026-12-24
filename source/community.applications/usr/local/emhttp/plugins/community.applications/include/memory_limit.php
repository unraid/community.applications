<?php
########################################
#                                      #
# Community Applications               #
# Copyright 2020-2026, Lime Technology #
# Copyright 2015-2026, Andrew Zawadzki #
#                                      #
# Licensed under GPL-2.0-or-later      #
# SPDX-License-Identifier:             #
#   GPL-2.0-or-later                   #
#                                      #
########################################

/**
 * Raises PHP's memory limit to 512M. A limit that is already higher, or no limit
 * (-1), is kept. Loaded with include_once by exec.php and helpers.php.
 *
 * After CA has run out of memory, the limit saved by memory_recovery.php is used
 * instead of 512M.
 */

include_once __DIR__ . "/memory_recovery.php";

$caMemoryLimit = trim(ini_get('memory_limit'));
$caMemoryUnits = ['K' => 1024, 'M' => 1024 ** 2, 'G' => 1024 ** 3];
$caMemoryLimit = (int)$caMemoryLimit * ($caMemoryUnits[strtoupper(substr($caMemoryLimit,-1))] ?? 1);

$caMemorySaved = caReadMemoryOverride()['newLimit'] ?? 0;

if ( $caMemoryLimit >= 0 && $caMemoryLimit < ($caMemorySaved ?: 512 * 1024 ** 2) ) {
	if ( $caMemorySaved ) {
		ini_set('memory_limit',(string)$caMemorySaved);
	} else {
		ini_set('memory_limit','512M');
	}
}
unset($caMemoryLimit, $caMemoryUnits, $caMemorySaved);
