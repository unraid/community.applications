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
 * Keeps CA usable after a request runs out of memory.
 *
 * When exec.php hits the memory limit, the shutdown function below saves double that
 * limit, and the page reloads. memory_limit.php applies the saved limit to every later
 * request, and the page shows a permanent warning (see skin.html).
 *
 * This happens at most CA_MEMORY_RAISES times. After that, running out of memory shows
 * the normal error banner, so the page can never reload in a loop.
 *
 * The file is directly in /tmp because CA deletes /tmp/community.applications, and
 * because a reboot should clear it. The installer deletes it, and another CA build
 * ignores it, so an update that fixes the problem starts again with the normal limit.
 *
 * Uses nothing else from CA, because it has to work before anything else is loaded.
 */

const CA_MEMORY_RAISES = 2;

// A test can define its own path first.
defined('CA_MEMORY_OVERRIDE') || define('CA_MEMORY_OVERRIDE', "/tmp/ca_memoryLimit.json");

/** Identifies the installed CA build. ca.md5 is different in every release. */
function caMemoryBuild(): string {
	return (string)@md5_file(dirname(__DIR__)."/ca.md5");
}

/** The contents of the saved file, from any build, or null if it is missing or damaged. */
function caLoadMemoryOverride(): ?array {
	if ( ! is_file(CA_MEMORY_OVERRIDE) ) return null;

	$saved = json_decode((string)@file_get_contents(CA_MEMORY_OVERRIDE), true);
	$failures = $saved['failures'] ?? null;
	if ( ! is_int($saved['newLimit'] ?? null) || ! is_array($failures) || ! $failures || ! array_is_list($failures) ) return null;
	foreach ( $failures as $failure ) {
		if ( ! is_int($failure['limit'] ?? null) || $failure['limit'] <= 0 || $failure['limit'] >= $saved['newLimit'] ) return null;
	}
	return $saved;
}

/** The saved limit and the failures that caused it, or null if this build has none. */
function caReadMemoryOverride(): ?array {
	$saved = caLoadMemoryOverride();
	return $saved && ($saved['build'] ?? null) === caMemoryBuild() ? $saved : null;
}

/** Path of the copy of the CA log from a failure: 1, 2, or "Last" if it raised nothing. */
function caMemoryLogFile(string $name): string {
	return preg_replace('/\.json$/', "", CA_MEMORY_OVERRIDE)."$name.log";
}

/** Existing files that describe the failures of this build, for the log downloads. */
function caMemoryLogFiles(): array {
	// A damaged file is included, because it is the reason that the limit is not raised
	if ( caLoadMemoryOverride() && ! caReadMemoryOverride() ) return [];
	$logs = array_map('caMemoryLogFile', array_merge(range(1, CA_MEMORY_RAISES), ["Last"]));
	return array_values(array_filter(array_merge([CA_MEMORY_OVERRIDE], $logs), 'is_file'));
}

/** The limit in bytes that a fatal error ran into, or 0 for any other error. */
function caExhaustedMemoryLimit(?array $error): int {
	if ( ($error['type'] ?? 0) !== E_ERROR ) return 0;
	return preg_match('/^Allowed memory size of (\d+) bytes exhausted/', $error['message'], $match) ? (int)$match[1] : 0;
}

/**
 * Save double the limit that was hit. Returns how many failures are saved now, or 0 if
 * the limit may not be raised again or the file could not be written in full.
 */
function caSaveMemoryOverride(int $limit, array $error, string $action): int {
	// Requests that fail together take turns, so each one sees what the last one saved.
	$lock = @fopen(CA_MEMORY_OVERRIDE.".lock", "c");
	if ( ! $lock || ! flock($lock, LOCK_EX) ) return 0;

	// A damaged file is kept: without its count, another raise could start a reload loop.
	if ( is_file(CA_MEMORY_OVERRIDE) && ! caLoadMemoryOverride() ) return 0;

	$saved = caReadMemoryOverride();
	$failures = $saved['failures'] ?? [];
	// A limit below the saved one means this request started before the last raise, or
	// that the saved limit has no effect. Another raise would not help either of them.
	if ( $saved && (count($failures) >= CA_MEMORY_RAISES || $limit < $saved['newLimit']) ) return 0;

	// A first failure makes the file from another build and any copied logs outdated
	if ( ! $saved ) array_map('unlink', array_filter(array_merge([CA_MEMORY_OVERRIDE], glob(caMemoryLogFile("*")) ?: []), 'is_file'));

	$failures[] = [
		'limit'  => $limit,
		'action' => substr($action, 0, 100),
		'error'  => $error['message'],
		'file'   => $error['file'],
		'line'   => $error['line'],
		'time'   => date("Y-m-d H:i:s")
	];
	$json = json_encode(['newLimit' => $limit * 2, 'failures' => $failures, 'build' => caMemoryBuild()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

	// Written elsewhere first, so that no request can read half a file.
	$temp = CA_MEMORY_OVERRIDE.".tmp";
	if ( ! $json || @file_put_contents($temp, $json) !== strlen($json) || ! @rename($temp, CA_MEMORY_OVERRIDE) ) {
		@unlink($temp);
		return 0;
	}
	return count($failures);
}

/** Shutdown function for exec.php. The page reloads when it sees memoryRaised. */
function caRecoverFromOutOfMemory(): void {
	$error = error_get_last();
	$limit = caExhaustedMemoryLimit($error);
	if ( ! $limit ) return;

	// The warnings that file functions can raise below replace error_get_last(). The
	// feed lock cleanup in exec.php runs later and needs the real error.
	$GLOBALS['caFatalError'] = $error;

	// This function needs some memory too
	ini_set('memory_limit', (string)($limit * 2));

	$action = is_scalar($_POST['action'] ?? null) ? (string)$_POST['action'] : "";
	$number = caSaveMemoryOverride($limit, $error, $action);

	if ( function_exists("debug") && defined("CA_PATHS") ) {
		$result = $number ? "Limit raised from ".caFormatMemoryLimit($limit)." to ".caFormatMemoryLimit($limit * 2) : "Limit of ".caFormatMemoryLimit($limit)." not raised";
		debug("OUT OF MEMORY ($action) $result: {$error['message']} in {$error['file']} on line {$error['line']}");
		// Every page load starts a new CA log, so keep the one that shows this failure
		@copy(CA_PATHS['logging'], caMemoryLogFile($number ?: "Last"));
	}

	if ( ! $number || headers_sent() ) return;
	while ( ob_get_level() && @ob_end_clean() );
	header('Content-Type: application/json; charset=utf-8');
	echo json_encode(['memoryRaised' => true]);
}

/** Bytes as PHP writes a limit: 512M, 1G. */
function caFormatMemoryLimit(int $bytes): string {
	foreach ( ['G' => 1024 ** 3, 'M' => 1024 ** 2, 'K' => 1024] as $unit => $size ) {
		if ( $bytes >= $size && $bytes % $size === 0 ) return ($bytes / $size).$unit;
	}
	return (string)$bytes;
}
