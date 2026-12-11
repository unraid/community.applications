<?php
/* Copyright 2026, Lime Technology
 * Licensed under GPL-2.0-or-later
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

/**
 * Determine whether an installed plugin URL represents an app-feed template.
 *
 * Exact URL equality remains the default identity rule. Community Applications
 * Official next builds and PR previews are bounded exceptions: their per-PR URL must remain installed
 * so WebGUI update checks follow the preview, while the Apps page must still
 * recognize the canonical CA template as installed.
 */
function caPluginUrlMatchesTemplate(string $installedUrl, string $templateUrl): bool {
	$installedUrl = strtolower(trim($installedUrl));
	$templateUrl = strtolower(trim($templateUrl));

	if ($installedUrl === $templateUrl) {
		return true;
	}

	$canonicalCaUrl = "https://raw.githubusercontent.com/unraid/community.applications/master/plugins/community.applications.plg";
	if ($templateUrl !== $canonicalCaUrl) {
		return false;
	}

	if (in_array($installedUrl, [
		"https://raw.githubusercontent.com/unraid/community.applications/next/plugins/community.applications.plg",
		"https://raw.githubusercontent.com/unraid/community.applications/next/plugins/community.applications-next.plg"
	], true)) {
		return true;
	}

	return preg_match(
		'#^https://raw\.githubusercontent\.com/unraid/community\.applications/pr-previews/pr/[1-9][0-9]*/community\.applications\.plg$#',
		$installedUrl
	) === 1;
}

/** Resolve the registered CA channel for version, changelog and update checks. */
function caInstalledPluginFile(string $directory = "/var/log/plugins"): string {
	$next = $directory . "/community.applications-next.plg";
	return is_file($next) ? $next : $directory . "/community.applications.plg";
}
