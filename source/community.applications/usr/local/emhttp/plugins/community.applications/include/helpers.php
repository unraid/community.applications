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
 * Shared helper routines for Community Applications (PHP).
 *
 * Template/feed JSON I/O, dockerman and plugin utilities, search and display
 * logic, moderation, statistics, translations wrappers, and UI-oriented helpers
 * used by exec.php, skins, and CLI scripts.
 */

include_once __DIR__ . "/memory_limit.php";
require_once __DIR__ . "/paths.php";
require_once __DIR__ . "/plugin_identity.php";

/**
 * Emit the hidden + checkbox <input> pair for a boolean settings toggle in the
 * Settings panel, driven entirely by the shipped default in default.cfg so that
 * changing a default can never desync the form (the bug class where a hardcoded
 * `?? "yes"` / `value='false'` drifted out of step with default.cfg).
 *
 * The default value tells us the vocabulary — true/false vs yes/no. The hidden
 * input carries the "off" value (posted when the box is unchecked); the checkbox
 * carries the "on" value; the box is checked when the live value (falling back
 * to the default when absent) equals the "on" value. So a setting whose default
 * is "yes"/"true" correctly renders checked.
 *
 * @param  string $name       Setting key — matches default.cfg and caSettings.
 * @param  array  $caDefaults Parsed default.cfg (Apps.page builds this).
 * @return string HTML for the two inputs.
 */
function caSettingSwitchInputs(string $name, array $caDefaults): string {
	$default = (string)($caDefaults[$name] ?? "no");
	$isBool  = ($default === "true" || $default === "false");
	$on      = $isBool ? "true"  : "yes";
	$off     = $isBool ? "false" : "no";
	$live    = (string)($GLOBALS['caSettings'][$name] ?? $default);
	$checked = ($live === $on) ? " checked" : "";
	// data-default-on lets the settings panel Default button restore each switch
	// to its default.cfg value client-side without another round trip.
	$defaultOn = ($default === $on) ? "1" : "0";
	$safeName = htmlspecialchars($name, ENT_QUOTES);
	return "<input type='hidden' name='{$safeName}' value='{$off}'>"
		. "<input type='checkbox' class='switch caSettingSwitch' name='{$safeName}' value='{$on}' data-default-on='{$defaultOn}'{$checked}>";
}

/**
 * Identify the templates cache on disk. Every write replaces the file, so this changes too.
 *
 * @return string Empty when there is no cache.
 */
function caTemplatesVersion() {
	clearstatcache(true, CA_PATHS['community-templates-info']);
	$stat = @stat(CA_PATHS['community-templates-info']);
	return $stat ? "{$stat['ino']}-{$stat['mtime']}-{$stat['size']}" : "";
}

/**
 * Populate $GLOBALS['templates'] from the on-disk templates JSON when not already set.
 *
 * Also calls getSettings(). Clears the stat cache so file_exists() is fresh.
 *
 * @return void
 */
function getGlobals() {
	clearstatcache();
	if ( is_file(CA_PATHS['community-templates-info']) ) {
		if ( ! isset($GLOBALS['templates']) ) {
			/* Taken before reading, so it can never be newer than the templates. */
			$GLOBALS['templatesVersion'] = caTemplatesVersion();
			$GLOBALS['templates'] = is_array($t = readJsonFile(CA_PATHS['community-templates-info'])) ? $t : [];
		}
	} else {
		$GLOBALS['templates'] = [];
	}
	getSettings();
}

/**
 * Re-populate $GLOBALS['templates'] from the heavyweight full templates JSON.
 *
 * Unlike getGlobals(), reads the file that retains Config/Network/etc. fields.
 * Also calls getSettings().
 *
 * @return void
 */
function getFullGlobals() {
	$GLOBALS['templates'] = is_array($t = readJsonFile(CA_PATHS['community-templates-info-full'])) ? $t : [];
	getSettings();
}

/**
 * Load CA + Dynamix + Unraid settings into $GLOBALS['caSettings'].
 *
 * Reads /etc/unraid-version, dynamix.cfg, and community.applications.cfg, then
 * sets derived flags: dockerSearch (off when Docker isn't running) and the
 * NoInstalls warning flag when the user hasn't accepted yet.
 *
 * @return void
 */
function getSettings() {

	$unRaidSettings = parse_ini_file("/etc/unraid-version");

	$GLOBALS['caSettings'] = parse_plugin_cfg("community.applications");
	$GLOBALS['caSettings']['dockerSearch']  = "yes";
	$GLOBALS['caSettings']['unRaidVersion'] = $unRaidSettings['version'];
	$GLOBALS['caSettings']['favourite']     = isset($GLOBALS['caSettings']['favourite']) ? str_replace("*","'",$GLOBALS['caSettings']['favourite']) : "";

	// $GLOBALS['caSettings']['maxPerPage']    = (integer)$GLOBALS['caSettings']['maxPerPage'] ?: 12; // Handle possible corruption on file
	//if ( $GLOBALS['caSettings']['maxPerPage'] < 6 ) $GLOBALS['caSettings']['maxPerPage'] = 12;

	if ( ! is_file(CA_PATHS['warningAccepted']) ) {
		$GLOBALS['caSettings']['NoInstalls'] = true;
	}
	if ( ! caIsDockerRunning() ) {
		$GLOBALS['caSettings']['dockerSearch'] = "no";
	}
}

/**
 * Resolve the active app-feed URL path key, honoring the useCloudflareCDN setting.
 *
 * @param  string $key Base CA_PATHS key (application-feed* family).
 * @return string
 */
function caFeedPath(string $key): string {
	/* Each logical feed key resolves to one of two concrete CA_PATHS entries:
	   the unraid.net mirror (<key>-unraidnet, the default) or the Cloudflare CDN
	   mirror (<key>-cdn) when the useCloudflareCDN setting is on. Fall back to the
	   unraid.net mirror if the CDN variant is missing so a stray key/setting can
	   never return null (the declared string return type would otherwise fatal). */
	$useCdn  = (($GLOBALS['caSettings']['useCloudflareCDN'] ?? "no") === "yes");
	$variant = $useCdn ? "{$key}-cdn" : "{$key}-unraidnet";

	return CA_PATHS[$variant] ?? CA_PATHS["{$key}-unraidnet"] ?? "";
}

/**
 * Admin mode = dev mode on AND the on-disk admin marker present
 * (/boot/config/plugins/community.applications/admin). Single source of truth
 * for the gate on moderator-only affordances (internal "CA" diff, the per-repo
 * and global Duplicates finders) — previously duplicated inline across exec.php,
 * skin.php, skin_helpers.php, skin.html and diff.php.
 *
 * clearstatcache on the marker so a freshly-created file is picked up without a
 * php-fpm restart; the call is cheap and admin mode is a dev-box-only path.
 *
 * @return bool
 */
function caIsAdmin() {
	if ( ($GLOBALS['caSettings']['dev'] ?? "no") !== "yes" ) return false;
	clearstatcache(true, CA_PATHS['caAdmin']);
	return is_file(CA_PATHS['caAdmin']);
}

/**
 * Whether the home/startup screen has already been rendered this session — i.e.
 * the per-tab startupDisplayed marker exists. Single source of truth for the
 * check so if the marker's storage (file vs. something else) ever changes, only
 * this function needs updating instead of every is_file() call site.
 *
 * @return bool
 */
function caStartupDisplayed() {
	clearstatcache(true, CA_PATHS['startupDisplayed']);
	return is_file(CA_PATHS['startupDisplayed']);
}
/**
 * Persist the in-memory templates array to the slim on-disk JSON cache.
 *
 * Called only from force_update after a fresh DownloadApplicationFeed —
 * no-download cycles intentionally skip the moderate+write step (the
 * cache already reflects the last download's moderation output, and the
 * only thing that could legitimately invalidate it without a fresh
 * feed is an Unraid OS version change which reboots and wipes /tmp).
 *
 * Empty-input branch left in as a safety net for explicit cache-clear
 * callers; not currently exercised by the live code paths.
 *
 * @param  array<int,array<string,mixed>>  $templates
 * @return void
 */
function writeGlobals(&$templates) {
	if ( ! is_array($templates) || empty($templates) ) {
		@unlink(CA_PATHS['community-templates-info']);
		@unlink(CA_PATHS['community-templates-info-full']);
		unset($GLOBALS['templates']);
		return;
	}
	/* Write the templates as-is to the small cache — no second-pass strip.
	   The server's slim feed already arrives without the heavy fields, and
	   the full-feed fallback path explicitly writes the full cache itself
	   via writeJsonFile() so we don't reiterate the array here. */
	writeJsonFile(CA_PATHS['community-templates-info'], $templates);
	$GLOBALS['templates'] = $templates;
	/* Feed-ready signal: the slim cache just landed on disk, other CA
	   tabs can safely reload to pick up the new content. The background
	   full-feed hydrate writes only the full cache (via writeJsonFile
	   directly, bypassing writeGlobals), so it doesn't re-fire the
	   signal — install-time data hydrates silently. */
	signalFeedReady();
}

/**
 * Mark the templates feed as fully ready: touch the haveTemplates sentinel
 * (gates enableActionCentre's wait loop) so background subscribers can
 * tell when a download has completed.
 *
 * Cross-tab "another browser updated the feed" used to also publish on
 * an nchan channel here, but that was replaced with a polling-style
 * check in exec.php's pre-switch guard (see the `caFeedCheck` block
 * near the top of exec.php). The displayed-{tabId}.json file's
 * existence on disk is the canonical "this tab is still in sync"
 * signal; another tab's DownloadApplicationFeed wipes tempFiles
 * including that file, and the guard catches it on the stale tab's
 * next request.
 */
function signalFeedReady() {
	touch(CA_PATHS['haveTemplates']);
}

/**
 * Create/refresh the per-tab registration marker for the calling tab.
 *
 * Idempotent. Reads tabId from $_POST (the JS `post()` helper stamps it
 * on every request). Validates against the same shape paths.php uses for
 * per-tab cache file suffixes (`^[A-Za-z0-9_-]{8,64}$`) — anything outside
 * that range (empty, ".", "..", overlong, contains `/`) is rejected.
 *
 * Returns true when the marker is provably on disk after the call, false
 * if any step failed (validation, mkdir, touch). Callers that need to
 * acknowledge a successful registration to the client (the `registerTab`
 * action handler) inspect this return so the client doesn't arm
 * caFeedTrackingArmed against a marker that doesn't actually exist.
 *
 * Called from:
 *  - the `registerTab` action handler (initial registration on tab boot)
 *  - the successful exit of force_update() (the calling tab's marker was
 *    wiped along with tempFiles by DownloadApplicationFeed; the re-
 *    register confirms this tab is in sync with the freshly-pulled feed —
 *    other tabs stay unregistered so their next caFeedCheck surfaces
 *    the reload banner)
 *
 * @return bool
 */
function ensureTabRegistered(): bool {
	$tabId = (string)($_POST['tabId'] ?? '');
	if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $tabId)) {
		return false;
	}
	$dir = CA_PATHS['registeredTabs'];
	if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
		return false;
	}
	$path = $dir . '/' . $tabId;
	if (!@touch($path)) {
		return false;
	}
	return is_file($path);
}

/**
 * Copy template rows while stripping bulky keys for the slim on-disk cache.
 *
 * @param array $source
 * @param array<int,string> $keysToRemove
 * @return array
 */
function duplicateArrayWithoutKeys($source, $keysToRemove = []): array {
	$copy = [];
	foreach ($source as $index => $item) {
		// stamp index on the original
		if (is_array($item)) {
			$source[$index]['ArrayIndex'] = $index;
		}
		if (!is_array($item)) {
			$copy[$index] = $item;
			continue;
		}
		$row = $item;
		foreach ($keysToRemove as $key) {
			unset($row[$key]);
		}
		$row['ArrayIndex'] = $index;
		$copy[$index] = $row;
	}
	return $copy;
}
/**
 * Wrapper around Unraid's plugin() that caches attribute reads and sanitizes output.
 *
 * For "method" calls (dump, changes, install, etc.) the response is HTML-stripped
 * and the attribute cache is invalidated. For attribute reads, results are
 * persisted to CA_PATHS['pluginAttributesCache'] so subsequent reads avoid
 * re-parsing the XML.
 *
 * @param  string  $method       Plugin method name or attribute name.
 * @param  string  $plugin_file  Path to the .plg.
 * @param  bool    $dontCache    When true, bypass the attribute cache.
 * @return mixed Cached attribute value, sanitized method output, or false.
 */
function ca_plugin($method, $plugin_file = '',$dontCache = false) {
	static $attributeCache = [];
	static $PLUGIN_METHODS = ['dump', 'changes', 'alert', 'validate', 'check', 'checkall', 'update', 'remove', 'install', 'attributes'];

	if ( in_array($method, $PLUGIN_METHODS) ) {
		// clear the attribute cache if the method is not an attribute (avoids stale data)
		$attributeCache = [];
		dropAttributeCache();

		return strip_tags(html_entity_decode(@plugin($method,$plugin_file)));
	}

	//  If the method is not a method, then it's an attribute.  Populate the attribute cache if it's not already populated and return

	if ( ! is_file(CA_PATHS['pluginAttributesCache']) ) {
		$attributeCache = [];
	}

	if ( ! $dontCache ) {
		if ( empty($attributeCache) && file_exists(CA_PATHS['pluginAttributesCache']) ) {
			$attributeCache = readJsonFile(CA_PATHS['pluginAttributesCache']);
			if ( empty($attributeCache) ) {
				$attributeCache = [];
				dropAttributeCache();
			}
		}
		if ( $plugin_file) {
			$dirty = false;
			if ( is_file($plugin_file) ) {
				if ( !isset($attributeCache[$plugin_file]) ) {
					debug("ca_plugin: adding $plugin_file to the attribute cache");
					$xml = @simplexml_load_file($plugin_file, NULL, LIBXML_NOCDATA);
					if ( $xml ) {
						$attributes = $xml->attributes();
					} else {
						$attributes = false;
					}
					$attributeCache[$plugin_file] = (array)$attributes ?: ["error" => "no attributes present"];
					$dirty = true;
				}
			} else if ( isset($attributeCache[$plugin_file]) ) {
				unset($attributeCache[$plugin_file]);
				$dirty = true;
			}
			if ( $dirty ) {
				writeJsonFile(CA_PATHS['pluginAttributesCache'], $attributeCache);
			}

			// return the cached result if it exists.  If it doesn't return false;;
			return $attributeCache[$plugin_file]['@attributes'][$method]??false;

		} else {
			return strip_tags(html_entity_decode(@plugin($method,$plugin_file)));
		}
	} else {
		return strip_tags(html_entity_decode(@plugin($method,$plugin_file)));
	}
}
/**
 * Delete the on-disk plugin attribute cache file.
 *
 * @return void
 */
function dropAttributeCache() {
	debug("Dropping attribute cache");
	@unlink(CA_PATHS['pluginAttributesCache']);
}
/**
 * Convert a list array into a flag map keyed by value.
 *
 * Example: ["one","two"] with default true -> ["one"=>true,"two"=>true].
 *
 * @param  array<int,string>|mixed  $sourceArray
 * @param  mixed                    $defaultFlag
 * @return array<string,mixed>
 */
function arrayEntriesToObject($sourceArray,$defaultFlag=true) {
	return is_array($sourceArray) ? array_fill_keys($sourceArray,$defaultFlag) : [];
}
/**
 * Determine whether a queued plugin in /tmp/plugins/ is newer than the installed copy.
 *
 * Also honors the queued file's unRAID-min-version attribute so updates flagged
 * for a future OS aren't reported.
 *
 * @param  string  $filename  Plugin filename or path; only the basename matters.
 * @return bool
 */
function checkPluginUpdate($filename) {

	$filename = basename($filename);
	if ( ! is_file("/var/log/plugins/$filename") ) return false;
	$upgradeVersion = (is_file("/tmp/plugins/$filename")) ? ca_plugin("version","/tmp/plugins/$filename") : "0";
	$installedVersion = $upgradeVersion ? ca_plugin("version","/var/log/plugins/$filename") : 0;

	if ( $installedVersion < $upgradeVersion ) {
		$unRaid = ca_plugin("unRAID","/tmp/plugins/$filename");
		return ( $unRaid === false || version_compare($GLOBALS['caSettings']['unRaidVersion'],$unRaid,">=") ) ? true : false;
	}
	return false;
}
/**
 * Set pluginVersion and UpdateAvailable for an installed plugin.
 *
 * The cards, the app panel and the Action Centre all use this, so they agree,
 * except for CA itself, which only its panel offers.
 * The feed can lag behind a release, so pluginVersion becomes the newer of the
 * feed version and the copy in /tmp/plugins. Only a strictly newer version is an
 * update. Versions are compared with strcmp, as the plugin manager does, so
 * 2026.12.21a is newer than 2026.12.21. A saved UpdateAvailable is ignored.
 * UninstallOnly blocks installing a plugin, not updating it.
 *
 * @param  array<string,mixed> $template
 * @param  string              $filename  Installed plugin filename.
 * @return array<string,mixed>
 */
function caSetPluginUpdate(array $template, string $filename): array {
	$newest = (string)($template['pluginVersion'] ?? "");
	$staged = is_file("/tmp/plugins/$filename") ? (string)ca_plugin("version","/tmp/plugins/$filename") : "";
	if ( strcmp($newest,$staged) < 0 ) {
		$newest = $staged;
		$template['pluginVersion'] = $staged;
	}
	$template['UpdateAvailable'] = strcmp((string)ca_plugin("version","/var/log/plugins/$filename"),$newest) < 0;
	return $template;
}
/**
 * Return a unique temp filename under CA_PATHS['tempFiles'] (CA-Temp-XXXXXX).
 *
 * Creates the file as a side effect of tempnam(); caller is responsible for
 * cleanup.
 *
 * @return string Path to the new temp file.
 */
function randomFile() {

	return tempnam(CA_PATHS['tempFiles'],"CA-Temp-");
}
/**
 * Read a CA data file. Returns $default if the file is missing or unreadable.
 *
 * Files are PHP-serialized (faster than JSON for these caches). Falls back to
 * json_decode for legacy serialized-as-JSON caches and for genuinely-JSON files
 * read through here (eg. docker's unraid-update-status.json); the fallback is
 * logged so persistently-JSON callers are visible.
 *
 * @param string $filename
 * @param array $default
 * @return mixed
 */
function readJsonFile($filename, $default = []) {
	// AJAX requests carry the action name; other callers (CLI / cron scripts,
	// plugin-install scripts, page renders) don't, so fall back to the running
	// script's basename instead of "Unknown" to identify the calling process.
	$caller = $GLOBALS['action'] ?? $_POST['action'] ?? (basename($_SERVER['SCRIPT_FILENAME'] ?? $_SERVER['SCRIPT_NAME'] ?? "") ?: "unknown");
	debug( "$caller - Read JSON file $filename");

	if ( ! is_file($filename) ) {
		debug("$filename not found");
		return $default;
	}

	$contents = @file_get_contents($filename);
	// allowed_classes => false: never instantiate objects from a cache file
	// (guards against PHP object injection if a cache is tampered with); our
	// caches are plain arrays. The b:0; check avoids treating a legitimately
	// serialized false as a failure and falling through to json_decode.
	$json = @unserialize($contents, ['allowed_classes' => false]);
	if ( $json === false && trim((string)$contents) !== 'b:0;' ) {
		debug("$caller - $filename is not serialized, falling back to json_decode");
		$json = json_decode($contents, true);
	}
	if ( $json === null || $json === false ) {
		debug("JSON Read Error ($filename)");
		return $default;
	}

	debug("Memory Usage:".round(memory_get_usage()/1048576,2)." MB");
	return $json;
}

/**
 * Return whether the Docker daemon appears to be running (cached).
 *
 * @return bool
 */
/**
 * The Home startup "Show More" sections (everything except the special Featured
 * row), used by the Home startup renderer (handleHomeStartupDisplay). The
 * left-menu Home submenu in skin.html hard-codes the same entries (it can't loop
 * this list because tr() echoes during page render) — keep the two in sync,
 * along with the default order in caHomeSectionOrder().
 * Each entry: type, text1 (label/des), text2 (subtitle), cat, sortby, sortdir.
 *
 * @return array<int,array<string,string>>
 */
function caHomeSections() {
	return [
		["type"=>"onlynew",       "text1"=>tr("Recently Added"),      "text2"=>tr("Check out these newly added applications from our awesome community"), "cat"=>"All",        "sortby"=>"FirstSeen",          "sortdir"=>"Down"],
		["type"=>"spotlight",     "text1"=>tr("Spotlight Apps"),      "text2"=>tr("Each month we highlight some of the amazing work from our community"),  "cat"=>"spotlight:", "sortby"=>"RecommendedDate",    "sortdir"=>"Down"],
		["type"=>"trending",      "text1"=>tr("Top Trending Apps"),   "text2"=>tr("Check out these up and coming apps"),                                  "cat"=>"All",        "sortby"=>"topTrending",        "sortdir"=>"Down"],
		["type"=>"topperforming", "text1"=>tr("Top New Installs"),    "text2"=>tr("These apps have the highest percentage of new installs"),               "cat"=>"All",        "sortby"=>"topPerforming",      "sortdir"=>"Down"],
		["type"=>"topPlugins",    "text1"=>tr("Most Popular Plugins"),"text2"=>tr("The most popular plugins installed by other Unraid users last month"), "cat"=>"plugins:",   "sortby"=>"previousMonthDownloads", "sortdir"=>"Down"],
		["type"=>"random",        "text1"=>tr("Random Apps"),         "text2"=>tr("An assortment of randomly chosen apps"),                                "cat"=>"homeRandom",        "sortby"=>"random",             "sortdir"=>"Down"],
	];
}

/**
 * Every Home row type in the user's saved order (homeSectionOrder in the cfg).
 *
 * Unknown and repeated types are dropped. A type missing from the saved list
 * (eg. a row added by a later CA release) goes back in after the row that
 * precedes it by default, so the result always holds each type exactly once.
 * Plain keys only, no tr(), so it is also safe to call during page render.
 *
 * @param  string|null $saved Comma separated types; null reads the saved setting.
 * @return array<int,string>
 */
function caHomeSectionOrder(?string $saved = null): array {
	$default = ["featured", "onlynew", "spotlight", "trending", "topperforming", "topPlugins", "random"];
	$saved = $saved ?? (string)($GLOBALS['caSettings']['homeSectionOrder'] ?? "");
	$order = array_values(array_unique(array_intersect(explode(",", $saved), $default)));
	if ( ! $order ) return $default;
	foreach ($default as $index => $type) {
		if ( in_array($type, $order, true) ) continue;
		$previous = $index ? array_search($default[$index - 1], $order, true) : false;
		array_splice($order, $previous === false ? 0 : $previous + 1, 0, [$type]);
	}
	return $order;
}

function caIsDockerRunning() {
	static $dockerRunning = null;

	if ($dockerRunning !== null) {
		return $dockerRunning;
	}

	$pidFile = "/var/run/dockerd.pid";
	if (!is_file($pidFile)) {
		return $dockerRunning = false;
	}

	$pid = trim(@file_get_contents($pidFile));
	if ($pid === "") {
		return $dockerRunning = false;
	}

	if (!is_dir("/proc/$pid")) {
		return $dockerRunning = false;
	}

	return $dockerRunning = true;
}

/**
 * Persist an array as serialized PHP, or pretty JSON when opted in by an admin.
 *
 * @param string $filename
 * @param array $jsonArray
 * @return void
 */
function writeJsonFile($filename,&$jsonArray) {
	debug(($_POST['action']??'Unknown')." - Write JSON File $filename");
	clearstatcache(true, CA_PATHS['jsonFormat']);
	$data = caIsAdmin() && is_file(CA_PATHS['jsonFormat'])
		? json_encode($jsonArray, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
		: serialize($jsonArray);
	if ($data === false) {
		debug("JSON Encode Error ($filename): ".json_last_error_msg());
		return false;
	}
	$result = ca_file_put_contents($filename, $data);
	debug("Memory Usage:".round(memory_get_usage()/1048576,2)." MB");

	// The plugin script needs a templates.json in JSON format to update support URLs on plugins
	// If we're writing $templates, then save templates.json but filtered only for plugins to save space
	if ( $filename == CA_PATHS['community-templates-info'] ) {
		// array_values re-indexes to a flat JSON array - post_plugin_checks reads
		// this with an index loop ($db[$i]), so the keys must be sequential.
		$pluginJson = json_encode(array_values(array_map(function($t) {
			return ["PluginURL"=>$t['PluginURL']??null,"Support"=>$t['Support']??null];
		},array_filter($jsonArray, function($t1) {
			return $t1['Plugin']??false;
		}))),JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
		ca_file_put_contents(CA_PATHS['community-templates-info-old'],$pluginJson);
	}
	return $result !== false;
}

/**
 * Atomic file write via temp file rename; sets $GLOBALS['script'] alert on failure.
 *
 * @param string $filename
 * @param string $data
 * @param int $flags
 * @return int|false Bytes written or false
 */
function ca_file_put_contents($filename,&$data,$flags=0) {
	$contents = (string)$data; // not back into $data, that would change the caller's variable
	$dir = dirname($filename);
	if (!is_dir($dir)) @mkdir($dir, 0777, true);
	// Unique staging files keep concurrent writers from sharing an inode.
	$tmp = @tempnam($dir, '.ca-write-');
	$ok = false;
	if ($tmp !== false) {
		try {
			// tempnam can fall back to the system temp directory: refuse that.
			if (realpath(dirname($tmp)) === realpath($dir)) {
				$mode = is_file($filename) ? (fileperms($filename) & 0777) : (0666 & ~umask());
				$ok = @file_put_contents($tmp, $contents, $flags) === strlen($contents)
					&& @chmod($tmp, $mode) && @rename($tmp, $filename);
			}
		} finally {
			if (is_file($tmp)) @unlink($tmp);
		}
	}
	if (!$ok) {
		debug("Failed to write to $filename");
		$GLOBALS['script'] = "alert(".caJsArg("Failed to write to $filename").");";
	}
	return $ok ? strlen($contents) : false;
}

/**
 * Download a URL with cURL; optional proxy, progress publish, and flock when caching to $path.
 *
 * @param string $url
 * @param string $path If non-empty, response body is written here
 * @param int $timeout Seconds; 0 uses libcurl default
 * @return string|false Response body or false on failure
 */
function download_url($url, $path = "", $timeout = 0, $userAgent = "") {
	static $proxycfg = null;

	// Serialize concurrent downloads of the same URL to the same $path.
	// The previous JSON-based lock had race conditions (read/modify/write) and could leak locks
	// if $url was rewritten (e.g. proxy fallback). Use an OS-level flock instead.
	$lockHandle = null;
	$lockPath = "";
	$originalUrl = $url;
	if ($path) {
		@mkdir(CA_PATHS['downloadLocksDir'], 0777, true);
		$lockPath = CA_PATHS['downloadLocksDir'] . "/download_lock_" . hash("sha256", $originalUrl) . ".lock";
		$lockHandle = @fopen($lockPath, "c");
		if ($lockHandle) {
			// If we can grab the lock immediately, we're the downloader and may overwrite $path.
			// If another process is already downloading, wait for it to finish and then return its cached result.
			if (!@flock($lockHandle, LOCK_EX | LOCK_NB)) {
				debug("DOWNLOAD waiting for lock $originalUrl");
				@flock($lockHandle, LOCK_EX);
				clearstatcache();
				if (is_file($path) && @filesize($path) > 0) {
					debug("DOWNLOAD returning cached $originalUrl");
					$cached = @file_get_contents($path);
					@flock($lockHandle, LOCK_UN);
					@fclose($lockHandle);
					return $cached;
				}
				// Cache still missing/empty even after waiting: fall through and attempt download under the lock.
			}
		}
	}

	if ($proxycfg === null) {
		$proxycfg = ((! getenv("http_proxy")) && is_file("/boot/config/plugins/community.applications/proxy.cfg")) ? @parse_ini_file("/boot/config/plugins/community.applications/proxy.cfg") : false;
	}

	try {
		debug("DOWNLOAD starting $url\n");
		$startTime = time();
		$curl_options = [
			CURLOPT_ENCODING=>"",
			CURLOPT_FRESH_CONNECT=>true,
			CURLOPT_RETURNTRANSFER=>true,
			CURLOPT_FOLLOWLOCATION=>false,
			CURLOPT_FAILONERROR=>true,
			CURLOPT_NOPROGRESS=>false,
			CURLOPT_URL=>$url,
			CURLOPT_PROGRESSFUNCTION=>"testProgress"

		];


		if ( $timeout > 0 ) {
			$curl_options[CURLOPT_TIMEOUT] = $timeout;
			$curl_options[CURLOPT_CONNECTTIMEOUT] = $timeout;
		}

		if ( $userAgent !== "" ) {
			$curl_options[CURLOPT_USERAGENT] = $userAgent;
		}

		if ( $proxycfg ) {
			$curl_options[CURLOPT_PROXYPORT] = intval($proxycfg['port']);
			$curl_options[CURLOPT_HTTPPROXYTUNNEL] = intval($proxycfg['tunnel']);
			$curl_options[CURLOPT_PROXY] = $proxycfg['proxy'];
		}

		$ch = curl_init();
		curl_setopt_array($ch,$curl_options);

		$out = caCurlExecPublic($ch, $curl_options, $url);

		if ( curl_errno($ch) == 23 ) {
			debug("cURL error 23.  Switching encoding to deflate");

			// curl_close is NOP in php 8+ and issues a warning in 8.5+
			if ( PHP_MAJOR_VERSION < 8 ) {
				call_user_func('curl_close', $ch);
			}

			$curl_options[CURLOPT_ENCODING] = "deflate";
			$ch = curl_init();
			curl_setopt_array($ch,$curl_options);
			$out = caCurlExecPublic($ch, $curl_options, $url);
		}

		if ( $out === false && startsWith($url,CA_PATHS['pluginProxy']) ) {
			debug("Proxy error.  (cURL error: ".curl_error($ch).") Switching to direct download - $url");
			$url = str_replace(CA_PATHS['pluginProxy'],"",$url);
			$curl_options[CURLOPT_URL] = $url;
			if ( PHP_MAJOR_VERSION < 8 ) {
				call_user_func('curl_close', $ch);
			}
			sleep(3);
			$ch = curl_init();
			curl_setopt_array($ch,$curl_options);
			$out = caCurlExecPublic($ch, $curl_options, $url);
		}
		if ($path && $out !== false && ca_file_put_contents($path, $out) === false) {
			$out = false;
		}
		if ( $out === false ) {
			debug("cURL error: ".curl_error($ch));
			@unlink($path);
		}
		if ( PHP_MAJOR_VERSION < 8 ) {
			call_user_func('curl_close', $ch);
		}

		ca_publish("ca_downloadProgress","");
		$totalTime = time() - $startTime;
		debug("DOWNLOAD $url Time: $totalTime  RESULT: ".($out ? "true" : "false"));

		return $out ?: false;
	} finally {
		if ($lockHandle) {
			@flock($lockHandle, LOCK_UN);
			@fclose($lockHandle);
		}
	}
}

/**
 * Format a byte count as a short human-readable string (B through EB).
 *
 * @param int|float|string $bytes
 * @return string
 */
function MakeReadable($bytes) {
	if (!is_numeric($bytes) || $bytes < 0) {
		return "";
	}

	if ($bytes == 0) {
		return "0B";
	}

	$units = ['B','kB','MB','GB','TB','PB','EB'];
	$precision = [0,0,1,1,3,3,3];

	$i = (int)floor(log($bytes, 1024));
	$i = max(0, min($i, count($units) - 1));

	return round($bytes / pow(1024, $i), $precision[$i]).$units[$i];
}

/**
 * cURL progress callback: publishes download progress to the UI channel.
 *
 * @param resource $ch
 * @return int
 */
function testProgress($ch,$download_total,$download_current,$upload_total,$upload_current) {
	$testProgress = curl_getinfo($ch);

	if ( $download_total > 0 ) {
		$percentage = intval($download_current / $download_total * 100);
		ca_publish("ca_downloadProgress",basename($testProgress['url'])." - ".MakeReadable($download_current)." of ".MakeReadable($download_total)." at ".MakeReadable($testProgress['speed_download'])."/s ($percentage%)");
	} else {
		ca_publish("ca_downloadProgress",basename($testProgress['url'])." - ".MakeReadable($download_current)." at ".MakeReadable($testProgress['speed_download'])."/s");
	}
}

/**
 * Publish to nchan: uses publish_noDupe when available.
 *
 * @param string $endpoint
 * @param string $message
 * @return void
 */
function ca_publish($endpoint,$message) {
	if ( ! function_exists("publish_noDupe") ) {
		publish($endpoint,$message);
	} else {
		publish_noDupe($endpoint,$message);
	}
}

/**
 * Fetch JSON from URL, decode to array, optionally write via writeJsonFile.
 *
 * @param string $url
 * @param string $path   Optional path for decoded array
 * @param int    $timeout
 * @param bool   $shared When true (default), forwards $path to download_url so
 *                       its flock-based serializer engages — a second concurrent
 *                       call for the same URL blocks until the first finishes
 *                       and then returns the cached bytes. Legacy callers that
 *                       use a unique per-request temp path (eg. the primary
 *                       applicationFeed download) want false to keep the old
 *                       "each request gets its own download" behavior.
 * @return array|false
 */
function download_json($url,$path="",$timeout=0,$shared=true) {
	// download the URL, but don't save it yet
	$result = download_url($url, $shared ? $path : "", $timeout);
	if ( $result === false ) {
		if ( $shared ) @unlink($path);
		return false;
	}
	/* For $shared=false callers (DownloadApplicationFeed's per-request
	   tempfile), stash the raw bytes on $path so the legacy failure path
	   (buildDownloadFailureResponse / appFeedDownloadError) can inspect a
	   partial / malformed response. download_url already wrote the bytes
	   when $shared=true (path forwarded through). */
	if ( ! $shared && $path ) {
		ca_file_put_contents($path, $result);
	}
	// Decode and validate before caching — json_decode returns null for
	// malformed/non-JSON responses (eg. an HTML error page). Without this
	// guard a transient bad response would persist as a literal `null` cache
	// entry and silently poison every later read.
	$ret = json_decode($result,true);
	if ( ! is_array($ret) ) {
		debug("JSON decode error downloading $url: ".json_last_error_msg());
		/* Only nuke the cache file on shared-mode failures — for
		   $shared=false (caller-managed tempfile) leave the raw response
		   on $path so the legacy debug path keeps something to inspect. */
		if ( $shared ) @unlink($path);
		return false;
	}
	if ( $path ) {
		writeJsonFile($path,$ret);
	}
	return $ret;
}

/**
 * Scalar POST value, urldecoded. A field posted with a bracketed name arrives as
 * an array, which is not a scalar, so it yields $default instead of reaching
 * urldecode() and throwing a TypeError under PHP 8.
 *
 * @param string $setting POST key
 * @param mixed $default
 * @return mixed
 */
function getPost($setting,$default) {
	$value = $_POST[$setting] ?? null;
	return is_scalar($value) ? urldecode((string)$value) : $default;
}

/**
 * Raw POST value for an array-shaped field (no urldecode). A missing field or
 * a scalar where an array was expected yields an empty array so callers can
 * count() and iterate it without a TypeError.
 *
 * @param string $setting POST key
 * @return array<mixed>
 */
function getPostArray($setting) {
	$value = $_POST[$setting] ?? null;
	return is_array($value) ? $value : [];
}

/**
 * Return var_dump output as a string (for logging/debug).
 *
 * @param mixed $mixed
 * @return string
 */
function var_dump_ret($mixed = null) {
	ob_start();
	var_dump($mixed);
	$content = ob_get_contents();
	ob_end_clean();
	return $content;
}
/**
 * Determine whether $haystack begins with $needle.
 *
 * When $needle is an array, returns true when any candidate matches.
 *
 * @param  string                       $haystack
 * @param  string|array<int,string>     $needle
 * @return bool
 */
function startsWith($haystack, $needle) {
	if ( is_array($needle) ) {
		foreach ($needle as $need) {
			if ( startsWith($haystack,$need) )
				return true;
		}
		return false;
	}
	if ( !is_string($haystack) || ! is_string($needle) ) return false;
	return $needle === "" || strripos($haystack, $needle, -strlen($haystack)) !== FALSE;
}
/**
 * Determine whether $string ends with $endString.
 *
 * When $endString is an array, returns true when any candidate matches.
 *
 * @param  string                       $string
 * @param  string|array<int,string>     $endString
 * @return bool
 */
function endsWith($string, $endString) {
	if ( is_array($endString) ) {
		foreach ($endString as $end) {
			if (endsWith($string,$end) )
				return true;
		}
		return false;
	}
	$len = strlen($endString);
	if ($len == 0) {
		return true;
	}
	return (substr($string, -$len) === $endString);
}
/**
 * Replace only the first occurrence of $needle in $haystack with $replace.
 *
 * @param  string  $haystack
 * @param  string  $needle
 * @param  string  $replace
 * @return string
 */
function first_str_replace($haystack, $needle, $replace) {
	$pos = strpos($haystack, $needle);
	return ($pos !== false) ? substr_replace($haystack, $replace, $pos, strlen($needle)) : $haystack;
}
/**
 * Replace only the last occurrence of $needle in $haystack with $replace.
 *
 * @param  string  $haystack
 * @param  string  $needle
 * @param  string  $replace
 * @return string
 */
function last_str_replace($haystack, $needle, $replace) {
	$pos = strrpos($haystack, $needle);
	return ($pos !== false) ? substr_replace($haystack, $replace, $pos, strlen($needle)) : $haystack;
}
/**
 * Sort a list of apps in place by global $sortOrder (sortBy + sortDir).
 *
 * Works out each app's sort key once and lets PHP sort the keys, which is far
 * faster than a usort() callback. Downloads and trends compare as numbers,
 * everything else as lowercase text. "Name" is mapped to "SortName" so " - "
 * normalized titles sort correctly. Ties keep their order.
 *
 * @param  array<int|string,array<string,mixed>>  $list  Modified in place; keys are renumbered.
 * @return void
 */
function mySort(array &$list): void {
	global $sortOrder;

	if ( count($list) < 2 ) {
		$list = array_values($list);
		return;
	}

	$sortBy = $sortOrder['sortBy'] == "Name" ? "SortName" : $sortOrder['sortBy'];
	$isNumber = in_array($sortBy, ["downloads","trendDelta","trending","previousMonthDownloads","totalDownloads"], true);

	$keys = [];
	foreach ($list as $index => $item) {
		$value = $item[$sortBy] ?? "";
		$keys[$index] = $isNumber && is_numeric($value) ? $value : strtolower($value);
	}
	if ( $sortOrder['sortDir'] == "Down" ) {
		arsort($keys);
	} else {
		asort($keys);
	}

	$sorted = [];
	foreach ($keys as $index => $key) {
		$sorted[] = $list[$index];
	}
	$list = $sorted;
}

/**
 * Sort comparator: favourite repository first (RepoName).
 *
 * @param array<string,mixed> $a
 * @param array<string,mixed> $b
 * @return int
 */
function repositorySort($a,$b) {

	if ( $a['RepoName'] == $GLOBALS['caSettings']['favourite'] ) return -1;
	if ( $b['RepoName'] == $GLOBALS['caSettings']['favourite'] ) return 1;
	return 0;
}

/**
 * Sort comparator: favourite repository first (Repo field).
 *
 * @param array<string,mixed> $a
 * @param array<string,mixed> $b
 * @return int
 */
function favouriteSort($a,$b) {

	if ( $a['Repo'] == $GLOBALS['caSettings']['favourite'] ) return -1;
	if ( $b['Repo'] == $GLOBALS['caSettings']['favourite'] ) return 1;
	return 0;
}
/**
 * Locate the first index in $array whose [$key] equals $value.
 *
 * Returns the index, or `false` when not found. Iteration starts at
 * $startingIndex which lets callers resume past previously matched rows.
 *
 * When $caseInsensitive is true the match is a lowercased string compare
 * (both sides cast to string), useful for things like TemplateURL lookups.
 * Otherwise the comparison is the loose == used historically.
 *
 * @param  array<int|string,array<string,mixed>>  $array
 * @param  string                                 $key
 * @param  mixed                                  $value
 * @param  int                                    $startingIndex
 * @param  bool                                   $caseInsensitive
 * @return int|string|false
 */
function searchArray($array,$key,$value,$startingIndex=0,$caseInsensitive=false) {
	if (is_array($array) && count($array) ) {
		$needle = $caseInsensitive ? strtolower((string)$value) : null;
		foreach ($array as $i => $item) {
			if ( $i < $startingIndex ) {
				continue;
			}
			$itemValue = $item[$key] ?? null;
			if ( $caseInsensitive ) {
				if ( strtolower((string)$itemValue) === $needle ) {
					return $i;
				}
			} else if ( $itemValue == $value ) {
				return $i;
			}
		}
	}
	return false;
}

/**
 * Find a container row by Name. A missing name is null, never index 0.
 * searchArray() returns false on a miss, and PHP treats false as 0.
 *
 * @param  array<int|string,array<string,mixed>> $containers
 * @param  string                                 $name
 * @return array<string,mixed>|null
 */
function caContainerByName(array $containers, string $name): ?array {
	$index = searchArray($containers, "Name", $name);
	if ( $index === false || !isset($containers[$index]) || !is_array($containers[$index]) ) {
		return null;
	}
	return $containers[$index];
}

/**
 * HTML-escape a feed value for text or an attribute.
 */
function caHtml(string $value): string {
	return htmlspecialchars($value, ENT_QUOTES);
}

/**
 * JSON literal safe to place in an HTML onclick or a single-quoted attribute.
 * The browser decodes entities before JavaScript runs, so htmlspecialchars
 * alone does not keep a quote inside a feed name from ending the JS string.
 */
function caJsArg(string $value): string {
	$encoded = json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
	return $encoded === false ? '""' : $encoded;
}

/**
 * True when curl followed redirects and the address it landed on is public http(s).
 *
 * @param  \CurlHandle|resource $curlHandle
 */
function caDownloadLandedOnPublicUrl($curlHandle): bool {
	$effective = curl_getinfo($curlHandle, CURLINFO_EFFECTIVE_URL);
	return is_string($effective) && caIsPublicHttpUrl($effective);
}

/**
 * True when $url, or the same URL with the CA download proxy prefix removed,
 * is a PluginURL in the current application feed.
 */
function caPluginInstallUrlInFeed(string $url): bool {
	$candidates = [$url];
	$proxy = (string)(CA_PATHS['pluginProxy'] ?? "");
	if ( $proxy !== "" && str_starts_with($url, $proxy) ) {
		$candidates[] = substr($url, strlen($proxy));
	}
	$apps = readJsonFile(CA_PATHS['community-templates-info']);
	if ( !is_array($apps) ) return false;
	foreach ( $candidates as $candidate ) {
		$candidate = str_replace(["&deprecated", "&incompatible"], "", $candidate);
		if ( $candidate !== "" && searchArray($apps, "PluginURL", $candidate) !== false ) {
			return true;
		}
	}
	return false;
}

/**
 * Accept only the default locale or one language-directory name inside $root.
 * en_US is stored as an empty locale. ".." and nested paths are rejected.
 */
function caLanguageSelectionAllowed(string $language, string $root): bool {
	if ( $language === "" ) return is_dir($root);
	if ( !preg_match('/^[A-Za-z0-9_-]+$/', $language) ) return false;
	$realRoot = realpath($root);
	$real = realpath($root."/".$language);
	if ( $realRoot === false || $real === false || !is_dir($real) ) return false;
	return $real === $realRoot.DIRECTORY_SEPARATOR.$language;
}

/**
 * Settings values are written as one quoted INI line. A quote or newline
 * would close that line and create another key.
 */
function caSettingsValueIsSingleLine(string $value): bool {
	return preg_match('/[\r\n\0"\\\\]/', $value) !== 1;
}

/**
 * Drop characters that would break out of a double-quoted INI value.
 */
function caIniScalar(string $value): string {
	return str_replace(["\r", "\n", "\0", '"', '\\'], "", $value);
}

/**
 * Synthesize docker-style trend arrays for plugin templates from `pluginStats`.
 *
 * pluginStats is a calendar-year map of MM => monthly install count plus
 * `T` (lifetime total). Dockers ship pre-baked `trends` / `trendsDate` /
 * `downloadtrend`; plugins don't, so we compute equivalents here so the
 * sidebar's Trend / Downloads-Per-Month / Total-Downloads charts (gated only
 * on those fields being populated) light up for plugins too.
 *
 * Strategy: walk a rolling window of up to 11 completed months ending at the
 * previous month (11 not 12 — the MM keys are year-agnostic, so going a full
 * 12 back would alias to the current partial month's key). Anchor the latest
 * cumulative on `T - currentMonthInstalls` and walk backwards subtracting
 * each month's installs. Pre-window history (anything older than the window)
 * collapses into the first point so the cumulative chart reflects real
 * lifetime growth. Iteration stops once we cross FirstSeen.
 *
 * @param  array<string,mixed>  $template  Mutated in place.
 * @return void
 */
function computePluginTrendsFromStats(&$template) {
	if ( ! ($template['PluginURL'] ?? false) ) return;
	if ( ! is_array($template['pluginStats'] ?? null) ) return;

	$stats = $template['pluginStats'];
	$total = (int)($stats['T'] ?? 0);
	if ( $total <= 0 ) return;

	$currentYear  = (int)date('Y');
	$currentMonth = (int)date('n');
	$firstSeen    = (int)($template['FirstSeen'] ?? 0);
	$firstSeenYear  = $firstSeen ? (int)date('Y', $firstSeen) : 0;
	$firstSeenMonth = $firstSeen ? (int)date('n', $firstSeen) : 0;

	/* pluginStats uses MM-only keys, so the same key is reused every year.
	   We can safely walk up to 11 months back from the last completed month
	   — going 12 back would collide with the current (partial) month's key.
	   Current month itself is excluded (partial data). */
	$points = []; // [['year'=>Y,'month'=>M], ...] oldest-last
	for ( $i = 1; $i <= 11; $i++ ) {
		$ts = mktime(0, 0, 0, $currentMonth - $i, 1, $currentYear);
		$y = (int)date('Y', $ts);
		$m = (int)date('n', $ts);
		if ( $firstSeen && ($y < $firstSeenYear || ($y === $firstSeenYear && $m < $firstSeenMonth)) ) {
			break; // earlier than FirstSeen — stop walking back
		}
		$points[] = ['year' => $y, 'month' => $m];
	}
	if ( count($points) < 2 ) return;
	$points = array_reverse($points); // chronological

	$monthly = [];
	$dates   = [];
	foreach ( $points as $p ) {
		$monthly[] = (int)($stats[sprintf('%02d', $p['month'])] ?? 0);
		$dates[]   = mktime(0, 0, 0, $p['month'], 1, $p['year']);
	}

	/* T includes the current (excluded) partial month — back it out so the
	   final cumulative anchors on end-of-previous-month. */
	$currentMonthInstalls = (int)($stats[sprintf('%02d', $currentMonth)] ?? 0);
	$anchor = max(0, $total - $currentMonthInstalls);

	$cumulative = array_fill(0, count($monthly), 0);
	$running    = $anchor;
	for ( $i = count($monthly) - 1; $i >= 0; $i-- ) {
		$cumulative[$i] = max(0, $running);
		$running       -= $monthly[$i];
	}

	$trends = [];
	foreach ( $monthly as $i => $cnt ) {
		$cum      = $cumulative[$i];
		$trends[] = $cum > 0 ? round(($cnt / $cum) * 100, 3) : 0;
	}

	$template['trends']        = $trends;
	$template['trendsDate']    = $dates;
	$template['downloadtrend'] = $cumulative;
	$template['trending']      = end($trends);
}

/**
 * Repair common template authoring mistakes so the rest of the pipeline can trust the row.
 *
 * Fixes default MinVer, derives Date/BrandNewApp, normalizes Deprecated /
 * Blacklist into real booleans, applies DeprecatedMaxVer, and clears
 * boilerplate "Container Path:" descriptions from Config entries. Also
 * synthesizes plugin-side trend arrays from pluginStats so the sidebar
 * charts work for plugins (see computePluginTrendsFromStats).
 *
 * @param  array<string,mixed>  $template
 * @return array<string,mixed>
 */
function fixTemplates($template) {
	computePluginTrendsFromStats($template);

	$previousMonth = date("m", strtotime("first day of previous month"));
	if ( $template['PluginURL'] ?? false ) {
		$template['previousMonthDownloads'] = is_array($template['pluginStats'] ?? null)
			? (int)($template['pluginStats'][$previousMonth] ?? 0)
			: -1;
	} else if ( is_array($template['downloadtrend'] ?? null) && count($template['downloadtrend']) >= 2 ) {
		$trend = array_values($template['downloadtrend']);
		$n     = count($trend);
		$template['previousMonthDownloads'] = (int)$trend[$n - 1] - (int)$trend[$n - 2];
	} else {
		$template['previousMonthDownloads'] = -1;
	}

	if ( $template['PluginURL'] ?? false ) {
		$template['totalDownloads'] = is_array($template['pluginStats'] ?? null)
			? (int)($template['pluginStats']['T'] ?? 0)
			: -1;
	} else if ( isset($template['downloads']) && is_numeric($template['downloads']) ) {
		$template['totalDownloads'] = (int)$template['downloads'];
	} else {
		$template['totalDownloads'] = -1;
	}

	if ( ! $template['MinVer'] ) $template['MinVer'] = ($template['Plugin']??false) ? "6.1" : "6.0";
	if ( ! ($template['Date']??null) ) $template['Date'] = (is_numeric($template['DateInstalled']??null)) ? $template['DateInstalled'] : 0;
	$template['Date'] = max($template['Date']??null,$template['FirstSeen']??null);
	if ($template['Date'] == 1) $template['Date'] = null;
	$firstSeen = $template['FirstSeen'] ?? null;
	if ( $firstSeen !== null && ($template['Date'] == $firstSeen) && ($firstSeen >= 1538357652) ) {# 1538357652 is when the new appfeed first started
		$template['BrandNewApp'] = true;
		$template['Date'] = null;
	}

	# fix where template author includes <Blacklist> or <Deprecated> entries in template (CA used booleans, but appfeed winds up saying "FALSE" which equates to be true
	$template['Deprecated'] = filter_var($template['Deprecated']??null,FILTER_VALIDATE_BOOLEAN);
	$template['Blacklist'] = filter_var($template['Blacklist']??null,FILTER_VALIDATE_BOOLEAN);

	if ( ($template['DeprecatedMaxVer']??null) && version_compare($GLOBALS['caSettings']['unRaidVersion'],$template['DeprecatedMaxVer'],">") )
		$template['Deprecated'] = true;

	if ( $template['Config']??null ) {
		if ( $template['Config']['@attributes'] ?? false ) {
			if (preg_match("/^(Container Path:|Container Port:|Container Label:|Container Variable:|Container Device:)/",$template['Config']['@attributes']['Description']??"") ) {
				$template['Config']['@attributes']['Description'] = "";
			}
		} else {
			if (is_array($template['Config'])) {
				foreach ($template['Config'] as &$config) {
					if (preg_match("/^(Container Path:|Container Port:|Container Label:|Container Variable:|Container Device:)/",$config['@attributes']['Description']??"") ) {
						$config['@attributes']['Description'] = "";
					}
				}
			}
		}
	}
	return $template;
}
/**
 * Correct a host path of a template: use the appdata folder of the Docker settings, and move a
 * path on a disk or pool that is not there to one that is.
 *
 * @param  string   $path
 * @param  string   $appdataPath  Without a slash at the end. Empty when it is not set.
 * @param  string[] $mounts       The mount points in /mnt. Paths on these stay.
 * @param  string   $newDisk      The disk or pool to use instead. Empty when there is none.
 * @return string
 */
function fixHostPath($path,$appdataPath,$mounts,$newDisk) {
	$path = trim($path);
	$default = str_replace("/","/+",preg_quote(rtrim(CA_PATHS['defaultAppdataPath'],"/"),"#")); // also with double slashes
	if ( $appdataPath && preg_match("#^$default(?=/|$)#i",$path,$found) )
		$path = $appdataPath.substr($path,strlen($found[0]));

	if ( preg_match('#^/+mnt/+([^/]+)(.*)#is',$path,$parts) ) {
		$parts[2] = preg_replace('#/+#',"/",$parts[2]);
		$path = "/mnt/$parts[1]$parts[2]";
		foreach (["strpos","stripos"] as $find) // the exact name first, then one with other capitals
			foreach ($mounts as $mount)
				if ( $find("$path/","$mount/") === 0 ) return $mount.substr($path,strlen($mount));

		if ( $newDisk ) $path = "/mnt/$newDisk$parts[2]";
	}

	return $path;
}

/**
 * Linux makes a second folder when only the capitals are different. Use the folders that exist.
 *
 * @param  string $path
 * @return string
 */
function fixPathCase($path) {
	if ( strpos($path,"/") !== 0 ) return $path; // the name of a Docker volume

	$folders = explode("/",$path);
	$parent = "";
	foreach ($folders as &$folder) {
		$existing = @scandir("$parent/");
		if ( ! $existing ) break;
		if ( ! in_array($folder,$existing,true) ) {
			foreach ($existing as $name) {
				if ( strtolower($name) === strtolower($folder) ) {
					$folder = $name;
					break;
				}
			}
		}
		$parent .= "/$folder";
	}
	return implode("/",$folders);
}

/**
 * Build a dockerMan-compatible XML string from a CA template array.
 *
 * Promotes Overview into Description, normalizes Network/Config attributes,
 * sanitizes Requires links, and delegates to arrayToXml().
 *
 * @param  array<string,mixed>  $template
 * @return string|false False when PHP could not write the XML.
 */
function makeXML($template) {
	# ensure its a v2 template if the Config entries exist
	if ( isset($template['Config']) && ! isset($template['@attributes']) )
		$template['@attributes'] = ["version"=>2];

	if ($template['Overview']) $template['Description'] = $template['Overview'];

	fixAttributes($template,"Network");
	fixAttributes($template,"Config");

# Sanitize the Requires entry if there is any CA links within it
	if ($template['Requires'] ?? false) {
		// The marks are the ones that caProtectSearchMarkers and caApplySidebarSearchLinksJs know: //name\\, //**name**\\ and //URL:address\\
		$template['Requires'] = preg_replace('~(?<!:)//(?:\*\*([^*\\\\\r\n]{1,200})\*\*|(URL:[^\\\\\s]{1,196}?)|((?:(?!//)[^\\\\\x00-\x1f]){1,200}?))(?:\\\\|&#92;){2}~i','$1$2$3',$template['Requires']);
	}
	return arrayToXml("Container",$template);
}
/**
 * Reshape appfeed-style Network/Config entries into the form of arrayToXml() (in place).
 *
 * Single-entry @attributes/value pairs get wrapped into a list; existing list
 * entries are pivoted to @attributes/@value.
 *
 * @param  array<string,mixed>  $template
 * @param  string               $attribute  Key to fix ("Network" or "Config").
 * @return void
 */
function fixAttributes(&$template,$attribute) {
	if ( ! isset($template[$attribute]) ) return;
	if ( ! is_array($template[$attribute]) ) return;
	if ( isset($template[$attribute]['@attributes']) ) {
		$template[$attribute][0]['@attributes'] = $template[$attribute]['@attributes'];
		if ( $template[$attribute]['value'])
			$template[$attribute][0]['value'] = $template[$attribute]['value'];

		unset($template[$attribute]['@attributes']);
		unset($template[$attribute]['value']);
	}

	if ( $template[$attribute] ) {
		foreach ($template[$attribute] as $tempArray)
			$tempArray2[] = isset($tempArray['value']) ? ['@attributes'=>$tempArray['@attributes'],'@value'=>$tempArray['value']] : ['@attributes'=>$tempArray['@attributes']];
		$template[$attribute] = $tempArray2;
	}
}
/**
 * Test a template's MinVer/MaxVer/IncompatibleVersion against the running Unraid version.
 *
 * Reads $GLOBALS['caSettings']['unRaidVersion']. Returns true when the app is
 * compatible with the running OS.
 *
 * @param  array<string,mixed>  $template
 * @return bool
 */
function versionCheck($template) {

	if ( $template['IncompatibleVersion']??null ) {
		if ( ! is_array($template['IncompatibleVersion']) ) {
			$incompatible[] = $template['IncompatibleVersion'];
		} else {
			$incompatible = $template['IncompatibleVersion'];
		}
		foreach ($incompatible as $ver) {
			if ( $ver == $template['pluginVersion'] ) return false;
		}
	}

	if ( ($template['MinVer']??null) && ( version_compare($template['MinVer'],$GLOBALS['caSettings']['unRaidVersion']) > 0 ) ) return false;
	if ( ($template['MaxVer']??null) && ( version_compare($template['MaxVer'],$GLOBALS['caSettings']['unRaidVersion']) < 0 ) ) return false;
	return true;
}

/**
 * Recursively strip risky XML-like markup from template string fields (in place).
 *
 * @param array<string,mixed> $template
 * @return void
 */
function removeXMLtags(&$template, $isTemplate = true) {
	foreach ($template as $key => &$element) {
		if ( is_array($element) ) {
			removeXMLtags($element, false);
			continue;
		}

		$value = (string)($element ?? "");

		/* Normalize the multi line display encoding the feed bakes into text
		   fields so it does not surface downstream as a literal br or nbsp:
		   break tags become newlines, carriage returns (including the ones the
		   feed pads line ends with) are dropped, the non breaking spaces it uses
		   for indentation collapse to ordinary spaces, and per line leading
		   indentation is removed. This only converts breaks and collapses
		   whitespace. It never unescapes content or introduces markup, so the
		   tag stripping below is unaffected and clean fields keep their
		   existing entity escaping. */
		$value = preg_replace('#<br\s*/?>#i', "\n", $value) ?? $value;
		$value = str_replace(["\r", "&#xD;", "&#13;", "&#x0D;"], "", $value);
		$value = str_replace(["&nbsp;", "&#160;", "&#xA0;"], " ", $value);
		$value = preg_replace('/^[ \t]+/m', "", $value) ?? $value;

		/* Description entities and comparisons stay as text. Other fields retain
		   their existing decode-and-strip behavior. */
		$isDescription = $isTemplate && in_array($key, ['Overview', 'Description', 'OriginalOverview', 'OriginalDescription', 'CardDescription'], true);
		$decoded = $isDescription ? $value : htmlspecialchars_decode($value);
		if ($isDescription) {
			$decoded = caProtectDescriptionAngles($decoded);
		}
		$decoded = str_replace("<br>", "\n", $decoded);
		if ( trim($decoded) !== trim(strip_tags($decoded)) ) {
			$element = str_replace(["<", ">"], ["", ""], $decoded);
		} else {
			$element = $value;
		}
	}
}
/**
 * Read a dockerMan/CA template XML into an array and apply CA-specific fixups.
 *
 * Strips dangerous markup, fills in missing keys, derives Author / DockerHubName /
 * SortName, and (unless $generic) increments global $statistics counters.
 *
 * @param  string  $xmlfile
 * @param  bool    $generic  When true, return the raw parsed array without CA fixups.
 * @param  bool    $stats    When true, tally plugin/docker counts in $statistics.
 * @return array<string,mixed>|false False when the file is missing or unparseable.
 */
function readXmlFile($xmlfile,$generic=false,$stats=true) {
	global $statistics;

	if ( ! $xmlfile || ! is_file($xmlfile) ) return false;
	$xml = file_get_contents($xmlfile);
	$o = xmlToArray($xml);
	if ( ! $o || ! is_array($o) ) return false;
	removeXMLtags($o);
	$o = addMissingVars($o);
	if ( ! $o ) return false;
	if ( $generic ) return $o;

	# Fix some errors in templates prior to continuing

	$o['Path']          = $xmlfile;
	$o['Author']        = getAuthor($o);
	$o['DockerHubName'] = strtolower($o['Name']);
	$o['Base']          = $o['BaseImage'] ?? "";
	$o['SortAuthor']    = $o['Author'];
	$o['SortName']      = $o['Name'];
	$o['Forum']         = $Repo['forum'] ?? "";
# configure the config attributes to same format as appfeed
# handle the case where there is only a single <Config> entry

	if ( isset($o['Config']['@attributes']) )
		$o['Config'] = ['@attributes'=>$o['Config']['@attributes'],'value'=>$o['Config']['value']];

	if ( $stats) {
		$statistics['plugin'] = $statistics['plugin'] ?? 0;
		$statistics['docker'] = $statistics['docker'] ?? 0;
		if ( $o['Plugin'] ) {
			$o['Author']     = $o['PluginAuthor'];
			$o['Repository'] = $o['PluginURL'];
			$o['SortAuthor'] = $o['Author'];
			$o['SortName']   = $o['Name'];
			$statistics['plugin']++;
		} else
			$statistics['docker']++;
	}
	return $o;
}
/**
 * Reapply moderation (Compatible/Featured/Deprecated/UninstallOnly) onto the in-memory templates.
 *
 * Moderation can be refreshed independently of the appfeed, so this is invoked
 * outside DownloadApplicationFeed() to keep $GLOBALS['templates'] current.
 *
 * @return void
 */
function moderateTemplates() {

	$templates = &$GLOBALS['templates'];

	if ( ! $templates ) return;
	$o = [];
	foreach ($templates as $template) {
		$template['Compatible'] = versionCheck($template);
		if ( ($template['MaxVer']??null) && version_compare($template['MaxVer'],$GLOBALS['caSettings']['unRaidVersion']) < 0 )
			$template['Featured'] = false;
		if ( $template['CAMinVer'] ?? false ) {
			$template['UninstallOnly'] = version_compare($template['CAMinVer'],$GLOBALS['caSettings']['unRaidVersion'],">=");
		}

		if ( ($template["DeprecatedMaxVer"]??null) && version_compare($GLOBALS['caSettings']['unRaidVersion'],$template["DeprecatedMaxVer"],">") )
			$template['Deprecated'] = true;

		$template['ModeratorComment'] = $template['CaComment'] ?? ($template['ModeratorComment']??null);
		$o[] = $template;
	}
	pluginDupe();
	$GLOBALS['templates'] = $o;

}
/**
 * Validate that $URL is a plausibly clickable public-internet http(s) URL.
 *
 * Rejects non-http(s) schemes, loopback IPv4/IPv6 (including bracketed,
 * mapped-v6, and decimal/hex bypass forms) so templates can't smuggle in
 * file://, javascript: or local-GUI redirects.
 *
 * @param  string  $URL
 * @return bool
 */
function validURL($URL) {
	/* filter_var alone accepts ftp:/file:/etc., so additionally require an
	   http(s) scheme — every place this is called is rendering a clickable
	   link from template-supplied data, and we don't want a malicious
	   template slipping in javascript:, file://, or scheme-less local paths
	   like /Main/Dashboard. Loopback hosts (localhost, 127.x, ::1, 0.0.0.0,
	   plus the decimal/hex/octal IPv4 bypasses browsers still resolve) are
	   also rejected so a template can't aim a click at the user's own GUI
	   through a "real" http URL. */
	if (!filter_var($URL, FILTER_VALIDATE_URL)) return false;
	if (!preg_match('/^https?:\/\//i', (string)$URL)) return false;
	$host = strtolower((string)parse_url((string)$URL, PHP_URL_HOST));
	if ($host === "") return false;
	/* Strip surrounding brackets from IPv6 literals so the comparisons below
	   work for both "[::1]" and "::1". */
	if ($host[0] === "[" && substr($host, -1) === "]") {
		$host = substr($host, 1, -1);
	}
	if ($host === "localhost" || $host === "0" || $host === "0.0.0.0" || $host === "::1" || $host === "0:0:0:0:0:0:0:1") return false;
	if (preg_match('/^127(?:\.\d{1,3}){3}$/', $host)) return false;
	/* IPv4-mapped IPv6 loopback: ::ffff:127.x.x.x */
	if (preg_match('/^::ffff:127(?:\.\d{1,3}){3}$/', $host)) return false;
	/* Decimal-encoded IPv4: a single integer the browser still resolves —
	   2130706432..2147483647 covers the 127.0.0.0/8 range. */
	if (ctype_digit($host)) {
		$asInt = (int)$host;
		if ($asInt === 0) return false;
		if ($asInt >= 2130706432 && $asInt <= 2147483647) return false;
	}
	/* Hex-encoded IPv4 (0x7f000001 etc.) */
	if (preg_match('/^0x[0-9a-f]+$/i', $host)) {
		$asInt = hexdec(substr($host, 2));
		if ($asInt === 0) return false;
		if ($asInt >= 0x7f000000 && $asInt <= 0x7fffffff) return false;
	}
	return true;
}

/**
 * Every hostname and address this server answers to, lowercase.
 *
 * Same sources as Management Access: emhttp's nginx.ini (LAN, WireGuard and
 * Tailscale names, plus the WAN ones that page leaves out) and the server name
 * from var.ini. The name in the current request covers reverse proxies.
 *
 * @return array<int,string>
 */
function caServerHostnames(): array {
	static $hosts = null;
	if ($hosts !== null) return $hosts;

	$found = [];
	foreach ((array)@parse_ini_file(CA_PATHS['nginx_ini']) as $key => $value) {
		if (preg_match('/^NGINX_\w*(?:FQDN|IP|MDNS)6?$/', (string)$key)) $found[] = $value;
	}
	$var = (array)@parse_ini_file(CA_PATHS['unRaidVars']);
	if (!empty($var['NAME'])) {
		$found[] = $var['NAME'];
		if (!empty($var['LOCAL_TLD'])) $found[] = $var['NAME'] . "." . $var['LOCAL_TLD'];
	}
	$found[] = parse_url("http://" . ($_SERVER['HTTP_HOST'] ?? ""), PHP_URL_HOST);

	$hosts = [];
	foreach ($found as $host) {
		$host = is_string($host) ? strtolower(trim($host, " .[]")) : "";
		if ($host !== "") $hosts[] = caShortIp($host);
	}
	return $hosts = array_values(array_unique($hosts));
}

/**
 * Rewrite an IPv6 address to its one standard spelling, as browsers do.
 *
 * @param  string $host Hostname or address without brackets
 * @return string Unchanged when it is not an IP address
 */
function caShortIp(string $host): string {
	$packed = filter_var($host, FILTER_VALIDATE_IP) ? @inet_pton($host) : false;
	return $packed === false ? $host : inet_ntop($packed);
}

/**
 * Test whether a host string resolves to a private or loopback address.
 *
 * Used by the README/changelog sanitizers, which need a stricter policy than
 * validURL — every link/image must point to the public internet, not LAN
 * hosts, link-local, ULA, etc. Decimal- and hex-encoded IPv4 bypasses are
 * normalized to dotted quads first; IPv6 ULA / link-local / IPv4-mapped
 * loopback are all recognized.
 *
 * @param  string  $host
 * @return bool
 */
function caIsPrivateOrLoopbackHost(string $host): bool {
	$host = strtolower(trim($host));
	if ($host === "") return true;
	/* Strip surrounding brackets from IPv6 literals. */
	if ($host[0] === "[" && substr($host, -1) === "]") {
		$host = substr($host, 1, -1);
	}
	/* A trailing dot is the same host: "tower.local." is "tower.local". */
	$host = rtrim($host, ".");
	if ($host === "") return true;
	$host = caShortIp($host);
	/* This server under any of its own names, including ones in public DNS. */
	if (in_array($host, caServerHostnames(), true)) return true;
	/* Any Unraid server ({ip}.{hash}.myunraid.net) or Tailscale machine. Not all
	   of myunraid.net: connect.myunraid.net is a public site. */
	if (preg_match('/(^|\.)([0-9a-f]{40}\.(my)?unraid\.net|ts\.net)$/', $host)) return true;
	/* Trivial hostname matches and the unspecified address. */
	if (in_array($host, ["localhost", "0", "0.0.0.0", "::", "0:0:0:0:0:0:0:0"], true)) return true;

	if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
		$parts = explode(".", $host);
		$b = [(int)$parts[0], (int)$parts[1], (int)$parts[2], (int)$parts[3]];
		if ($b[0] === 0)   return true;                                  // 0.0.0.0/8
		if ($b[0] === 10)  return true;                                  // 10.0.0.0/8
		if ($b[0] === 127) return true;                                  // 127.0.0.0/8 loopback
		if ($b[0] === 169 && $b[1] === 254) return true;                 // 169.254.0.0/16 link-local
		if ($b[0] === 172 && $b[1] >= 16 && $b[1] <= 31) return true;    // 172.16.0.0/12
		if ($b[0] === 192 && $b[1] === 168) return true;                 // 192.168.0.0/16
		if ($b[0] === 100 && $b[1] >= 64 && $b[1] <= 127) return true;   // 100.64.0.0/10 CGNAT, Tailscale
		return false;
	}
	/* Browsers also read 3232235777, 0xc0.0xa8.1.1 and 192.168.257 as IPv4.
	   Nothing legitimate is published that way, so refuse every such form. */
	if (preg_match('/(^|\.)([0-9]+|0x[0-9a-f]*)$/', $host)) return true;

	if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
		$packed = @inet_pton($host);
		if ($packed === false || strlen($packed) !== 16) return true;
		if ($packed === inet_pton("::1")) return true;                   // loopback
		if ($packed === inet_pton("::"))  return true;                   // unspecified
		$b0 = ord($packed[0]); $b1 = ord($packed[1]);
		if (($b0 & 0xFE) === 0xFC) return true;                          // fc00::/7 ULA
		if ($b0 === 0xFE && ($b1 & 0xC0) === 0x80) return true;          // fe80::/10 link-local
		/* IPv4-mapped (::ffff:0:0/96): pull out the embedded v4 and recurse. */
		if (substr($packed, 0, 10) === str_repeat("\x00", 10) && substr($packed, 10, 2) === "\xFF\xFF") {
			$v4 = sprintf("%d.%d.%d.%d", ord($packed[12]), ord($packed[13]), ord($packed[14]), ord($packed[15]));
			return caIsPrivateOrLoopbackHost($v4);
		}
		return false;
	}

	/* mDNS (.local) and explicit "internal" pseudo-TLDs resolve to LAN hosts
	   without any DNS lookup — same threat surface as RFC1918 IPs above.
	   `(^|\.)name$` anchors so both `foo.local` and the bare `local` /
	   `internal` / etc. hostnames are blocked — a typed `http://internal/`
	   would otherwise reach a hosts-file or search-domain alias. */
	if (preg_match('/(^|\.)local$/', $host)) return true;
	if (preg_match('/(^|\.)(internal|intranet|lan|home|corp|private)$/', $host)) return true;
	/* A name without a dot ("tower") only ever resolves on the local network. */
	if (strpos($host, ".") === false) return true;

	/* Domain name — without a DNS lookup we can't know where it points, so
	   accept it. DNS-rebinding-style attacks are a different threat model. */
	return false;
}

/**
 * Build a stable on-disk cache filename for a downloaded source URL.
 *
 * GitHub-hosted URLs (github.com, raw.githubusercontent.com,
 * objects.githubusercontent.com, codeload.github.com) get an "owner-repo-suffix"
 * shape so the .plg, template XML, and README for one repo land next to each
 * other on disk and the dev can eyeball what's cached. Non-GitHub URLs fall
 * back to a hash prefix so different hosts can't collide on the same suffix.
 *
 * `$suffixOverride` lets callers fix the trailing segment (eg. "readme.md" for
 * fallback `main`/`master` README URLs that would otherwise both cache as
 * `README.md` from the basename and step on each other). Everything is
 * normalized to a filename-safe charset — no slashes, no traversal.
 *
 * @param  string  $url
 * @param  string  $suffixOverride Optional fixed trailing segment; falls back to URL basename
 * @return string  Cache filename, or "" if the URL couldn't be parsed
 */
function caCacheKeyForUrl(string $url, string $suffixOverride = ""): string {
	$parts = @parse_url($url);
	if (!is_array($parts)) return "";
	$host = strtolower((string)($parts['host'] ?? ""));
	$path = (string)($parts['path'] ?? "");
	$query = (string)($parts['query'] ?? "");
	$segments = array_values(array_filter(explode("/", trim($path, "/"))));

	$clean = static function (string $s): string {
		$out = preg_replace('/[^A-Za-z0-9._-]/', '_', $s);
		return is_string($out) ? $out : "";
	};

	$suffix = $suffixOverride !== "" ? $suffixOverride : (basename($path) ?: "data");
	$suffix = $clean($suffix);
	if ($suffix === "" || $suffix === "." || $suffix === "..") $suffix = "data";

	$githubHosts = [
		"github.com", "www.github.com",
		"raw.githubusercontent.com", "www.raw.githubusercontent.com",
		"objects.githubusercontent.com", "codeload.github.com",
	];
	if (in_array($host, $githubHosts, true) && count($segments) >= 2) {
		$owner = $clean($segments[0]);
		$repo  = $clean($segments[1]);
		if ($owner !== "" && $repo !== "") {
			/* Include the query string when present so URLs that differ only by
			   `?v=…` / `?ref=…` etc. don't collide on the same cache file.
			   Hashed (not appended raw) so the resulting filename stays bounded
			   and filename-safe regardless of query length. */
			$qHash = $query !== "" ? "-" . substr(hash("sha256", $query), 0, 8) : "";
			return $owner . "-" . $repo . $qHash . "-" . $suffix;
		}
	}

	return substr(hash("sha256", $host . $path . "?" . $query), 0, 16) . "-" . $suffix;
}

/**
 * Cached wrapper for the sidebar's source-URL downloads (README, .plg, template
 * XML, and the dev-mode Plugin/Template modal). First call for a given URL
 * fetches over download_url() and writes the body to
 * CA_PATHS['templates-community']/$cacheName; later calls — from any code path
 * that asks for the same URL — short-circuit on the on-disk copy.
 *
 * Uses download_url() rather than a custom curl so corp-proxy users
 * (proxy.cfg) and the existing per-URL flock all keep working — concurrent
 * tabs racing the same .plg dedupe through download_url's lock and only one
 * actually hits the network. The 30s timeout caps stalled fetches; default
 * is libcurl-unbounded which we don't want on the sidebar's lazy-load path.
 *
 * Cache directory is wiped wholesale by DownloadApplicationFeed() (the
 * `rm -rf $tempFiles` step on appfeed refresh), so no explicit TTL or
 * invalidation is needed — stale-data risk caps at one feed refresh interval.
 *
 * @param  string  $url        Absolute https URL
 * @param  string  $cacheName  Result of caCacheKeyForUrl()
 * @return string Cached or freshly-fetched body, "" on failure
 */
function caFetchCachedSource(string $url, string $cacheName): string {
	if ($url === "" || $cacheName === "") return "";
	/* Defense in depth — caCacheKeyForUrl already sanitizes, but reject any
	   cacheName that could escape templates-community before touching the FS. */
	if (strpbrk($cacheName, "/\\") !== false || strpos($cacheName, "..") !== false) return "";

	$dir  = CA_PATHS['templates-community'];
	$path = $dir . "/" . $cacheName;

	if (is_file($path)) {
		$cached = @file_get_contents($path);
		if (is_string($cached) && $cached !== "") return $cached;
	}

	@mkdir($dir, 0777, true);
	$content = download_url($url, $path, 30);
	if (!is_string($content) || $content === "" || trim($content) === "") {
		/* download_url() already cleans up $path on failure (helpers.php
		   download_url unlinks when $out === false). Belt-and-suspenders. */
		@unlink($path);
		return "";
	}
	return $content;
}

/**
 * Find the .plg that has the change log of an installed plugin.
 *
 * That is the installed one, or the one in /tmp/plugins when that is an update. When the feed
 * has a later version than both, the .plg is downloaded and saved in /tmp/plugins, where
 * updating the plugin needs it too. Versions are compared as in caSetPluginUpdate().
 *
 * This does not use Unraid's "plugin check". Older Unraid versions then empty the file in
 * /tmp/plugins while it downloads, and a failed check deletes it, so updating the plugin at
 * that moment could save an empty file. Here the file is replaced in one step, or kept.
 *
 * @param  array<string,mixed> $template Plugin in the feed that is installed
 * @param  string              $feedTime Added to the URL, so it is downloaded once per feed
 * @return string Path, or "" when there is only an update that could not be downloaded
 */
function caInstalledPluginSource(array $template, string $feedTime): string {
	$name = basename($template['PluginURL']);
	$installed = "/var/log/plugins/$name";
	$update = "/tmp/plugins/$name";
	$feedVersion = (string)($template['pluginVersion'] ?? "");
	// Not from the attribute cache: another request can replace the file during the download.
	$read = static function (string $file): string {
		$xml = @simplexml_load_file($file);
		return $xml ? (string)$xml['version'] : "";
	};
	$latest = static function () use ($installed, $update, $read): array {
		$version = $read($installed);
		$updateVersion = $read($update);
		return strcmp($updateVersion,$version) > 0 ? [$updateVersion, $update] : [$version, $installed];
	};
	[$version, $file] = $latest();
	if ( strcmp($version,$feedVersion) >= 0 ) return $file;

	// A preview of CA has a URL of its own.
	$url = trim((string)ca_plugin("pluginURL",$installed)).$feedTime;
	// caCacheKeyForUrl() gives two branches of a repository the same name.
	$cacheName = hash("sha256",$url)."-$name";
	$content = caFetchCachedSource($url,$cacheName);
	$xml = $content === "" ? false : @simplexml_load_string($content);
	if ( ! $xml || (string)$xml['version'] === "" ) {
		// Such as an error page. Try again next time.
		@unlink(CA_PATHS['templates-community']."/$cacheName");
		return $file === $update ? $file : "";
	}

	// Unraid can have found an update in the meantime.
	[$version, $file] = $latest();
	if ( strcmp((string)$xml['version'],$version) <= 0 ) return $file;
	@mkdir(dirname($update),0755,true);
	if ( ca_file_put_contents($update,$content) === false ) return $file === $update ? $file : "";
	dropAttributeCache();
	return $latest()[1];
}

/**
 * Cache file for a repository's own README. Sits beside the other sidebar
 * sources, so an appfeed refresh clears it too. An empty file means "no README".
 *
 * @param  string $url https://raw.githubusercontent.com/{owner}/{repo}/HEAD/README.md
 * @return string
 */
function caGithubReadmeCachePath(string $url): string {
	return CA_PATHS['templates-community'] . "/github-readme-" . hash("sha256", strtolower($url)) . ".md";
}

/**
 * Download README.md from the root of a repository's default branch, for apps
 * whose template has no ReadMe. A missing file is cached too. Network errors
 * are not: they say nothing about the repository, so the next open retries.
 *
 * @param  string $url https://raw.githubusercontent.com/{owner}/{repo}/HEAD/README.md
 * @return string Empty when there is no README
 */
function caFetchGithubReadme(string $url): string {
	$cachePath = caGithubReadmeCachePath($url);
	if (is_file($cachePath)) return (string)@file_get_contents($cachePath);

	$response = caRegistryHttp($url, ["User-Agent: CommunityApplications"]);
	if (!$response || !in_array($response['status'], [200, 404], true)) return "";
	$content = $response['status'] === 200 ? trim($response['body']) : "";
	ca_file_put_contents($cachePath, $content);
	return $content;
}

/**
 * Stricter sibling of validURL: requires http(s) and a publicly routable host.
 *
 * Used in README/changelog sanitization where any pointer at a LAN host is
 * considered hostile.
 *
 * @param  string  $url
 * @return bool
 */
function caIsPublicHttpUrl(string $url): bool {
	if (!filter_var($url, FILTER_VALIDATE_URL)) return false;
	if (!preg_match('/^https?:\/\//i', $url)) return false;
	$host = (string)parse_url($url, PHP_URL_HOST);
	if ($host === "") return false;
	return !caIsPrivateOrLoopbackHost($host);
}

/**
 * Prepare the text of a search: hyphens count as spaces, and extra spaces are removed.
 *
 * @param  string|null  $text
 * @return string
 */
function searchText($text) {
	return trim(preg_replace('/[\s-]+/'," ",(string)$text));
}

/**
 * Test whether a filter string matches one or more candidate strings.
 *
 * In exact mode every filter word must match at least one candidate; in
 * non-exact mode any word match returns true.
 *
 * @param  string             $filter       Space-separated search terms.
 * @param  array<int,?string> $searchArray  Candidate strings.
 * @param  bool               $exact        When true, all words must match.
 * @return bool
 */
function filterMatch($filter,$searchArray,$exact=true) {
	$filter = searchText($filter);
	if ( $filter === "" ) return false;
	$filterwords = explode(" ",$filter);
	$foundword = 0;
	foreach ( $filterwords as $testfilter) {
		foreach ($searchArray as $search) {
			if ( ! $search ) continue;
			if ( stripos($search,$testfilter) !== false ) {
				$foundword++;
				break;
			}
		}
	}
	return $exact ? ($foundword == count($filterwords)) : ($foundword > 0);
}
/**
 * Compute and persist the set of plugin .plg filenames that occur more than once.
 *
 * Walks $GLOBALS['templates'] looking for plugin templates whose Repository
 * basename collides, and writes the dupe list to CA_PATHS['pluginDupes'] for
 * the Moderation view to surface.
 *
 * @return void
 */
function pluginDupe() {

	$pluginList = [];
	$dupeList = [];
	foreach ($GLOBALS['templates'] as $template) {
		if ( ($template['Plugin']??null) ) {
			if ( ! isset($pluginList[basename($template['Repository'])]) )
				$pluginList[basename($template['Repository'])] = 0;
			$pluginList[basename($template['Repository'])]++;
		}
	}
	foreach (array_keys($pluginList) as $plugin) {
		if ( $pluginList[$plugin] > 1 )
			$dupeList[$plugin] = 1;
	}
	writeJsonFile(CA_PATHS['pluginDupes'],$dupeList);
}
/**
 * Determine whether a plugin template's .plg file is installed and matches its PluginURL.
 *
 * @param  array<string,mixed>  $template
 * @return bool
 */
function checkInstalledPlugin($template) {

	$pluginName = basename($template['PluginURL']);
	if ( ! file_exists("/var/log/plugins/$pluginName") ) return false;

	if ( isset($template['hideFromCA']) ) return false;
	return caPluginUrlMatchesTemplate(
		(string) ca_plugin("pluginURL", "/var/log/plugins/$pluginName"),
		(string) $template['PluginURL']
	);
}

/**
 * Strip every non-alphanumeric character from $string.
 *
 * @param  string  $string
 * @return string
 */
function alphaNumeric($string) {
	/* Cast through `(string)` so a null caller doesn't trip the PHP 8.1+
	   deprecation `Passing null to parameter #3 ($subject) of type
	   array|string is deprecated`. */
	return preg_replace("/[^a-zA-Z0-9]+/", "", (string)($string ?? ""));
}

/**
 * Resolve the displayed author for a template (plugin or container).
 *
 * Plugin templates use PluginAuthor; otherwise the namespace part of the
 * Repository is extracted (after stripping common registry prefixes).
 *
 * @param  array<string,mixed>  $template
 * @return string
 */
function getAuthor($template) {
	/* Plugin templates carry the author in PluginAuthor, but some legacy
	   feed entries omit the field — return empty rather than emitting an
	   undefined-index warning on every popup render. */
	if ( isset($template['PluginURL']) ) return (string)($template['PluginAuthor'] ?? "");

	if ( isset($template['Author']) ) return strip_tags($template['Author']);
	$template['Repository'] = str_replace(["lscr.io/","ghcr.io/","registry.hub.docker.com/","library/"],"",$template['Repository']);
	$repoEntry = explode("/",$template['Repository']);
	if (count($repoEntry) < 2)
		$repoEntry[] = "";

	return strip_tags(explode(":",$repoEntry[count($repoEntry)-2])[0]);
}
/**
 * Format a template's category string for display (translated, truncated to 2 items by default).
 *
 * @param  string  $cat     Comma/colon/space-separated raw categories.
 * @param  bool    $popUp   When true, show the entire list; otherwise top-2 plus "and N more".
 * @return string
 */
function categoryList($cat,$popUp = false) {
	$cat = str_replace([":,",": "," "],",",$cat);
	$cat = rtrim($cat,": ");
	$all_cat = explode(",",$cat);
	foreach ($all_cat as $trcat)
		$all_categories[] = tr($trcat);

	$categoryList = $popUp ? $all_categories : array_slice($all_categories,0,2);

	if ( count($all_categories) > count($categoryList) ) {
		$excess = count($all_categories) - count($categoryList);
		$categoryList[] = " ".sprintf(tr("and %s more"),$excess);
	}
	return rtrim(implode(", ",$categoryList),", ");
}
/**
 * Truncate a comma-separated language author list to the first two entries plus "and N more".
 *
 * @param  string  $authors
 * @return string
 */
function languageAuthorList($authors) {
	$newAuthor = "";
	$allAuthors = explode(",",$authors);
	if ( count($allAuthors) > 3 ) {
		$newAuthors = array_slice($allAuthors,0,2);
		foreach ($newAuthors as $author) {
			$newAuthor .= trim($author).", ";
		}
		$excess = count($allAuthors) -2;
		$authors = rtrim($newAuthor,", ")." ".sprintf(tr("and %s more"),$excess);
	}
	return $authors;
}
/**
 * Translate a precise download count into a coarse "More than 1,000" display string.
 *
 * Returns "" for tiny counts unless $lowFlag is true, in which case the raw
 * count is returned verbatim.
 *
 * @param  int|float|string  $downloads
 * @param  bool              $lowFlag
 * @return string
 */
function getDownloads($downloads,$lowFlag=false) {
	$downloadCount = ["10000000000","5000000000","1000000000","500000000","100000000","50000000","25000000","10000000","5000000","2500000","1000000","500000","250000","100000","50000","25000","10000","5000","1000","500","100"];
	foreach ($downloadCount as $downloadtmp) {
		if ($downloads > $downloadtmp) {
			return sprintf(tr("More than %s"),number_format($downloadtmp));
		}
	}
	return ($lowFlag) ? $downloads : "";
}
/**
 * Stop a running Docker container by ID via the global DockerClient.
 *
 * @param  string  $id
 * @return void
 */
function myStopContainer($id) {
	global $DockerClient;

	$DockerClient->stopContainer($id);
}
/** Preserve text angles that strip_tags() would mistake for unfinished tags. */
function caProtectDescriptionAngles(string $text): string {
	return preg_replace('/<(?!\/?[a-z][^<>]*>|!--[\s\S]*?-->)/i', '&lt;', $text);
}

/**
 * Sanitize a template's [br]/[b]/<span> markup down to plain text plus minimal HTML.
 *
 * Pre-processes [br]/[b] codes, preserves entities, strips remaining tags, and
 * returns the trimmed result. Used to clean Previously Installed descriptions.
 *
 * @param  string|mixed  $Description
 * @return string
 */
function fixDescription($Description) {
	if ( !is_string($Description) ) {
		return "";
	}

	$Description = caProtectDescriptionAngles($Description);

	$patterns = [
		"#\[br\s*\]#i"   => "{}",
		"#\[b[\\\]*\s*\]#i" => "||",
		'#\[([^\]]*)\]#' => '<$1>',
		"#<span[^>]*>#si" => "",
		"#</span>#si"     => "",
		"#<[^>]*>#i"     => "",
	];

	$Description = preg_replace(
		array_keys($patterns),
		array_values($patterns),
		$Description
	);

	if ( $Description === null ) {
		return "";
	}

	$Description = strtr($Description, [
		"{}"    => "<br>",
		"||"    => "<b>",
	]);

	return trim(strip_tags($Description));
}
/**
 * Render the branch-tag <table> rows for the tag picker dialog.
 *
 * Builds a row per branch from $GLOBALS['templates'][$leadTemplate]['BranchID'],
 * HTML-escaping every user-controlled fragment.
 *
 * @param  int|string  $leadTemplate  Parent template ID.
 * @param  string      $rename        "true" -> use the rename install path.
 * @return string HTML <table> fragment.
 */
function formatTags($leadTemplate,$rename="false") {

	$templates = &$GLOBALS['templates'];
	if ( ! isset($templates[$leadTemplate]) ) {
		return tr("Something really went wrong here");
	}

	$template = $templates[$leadTemplate];
	$childTemplates = $template['BranchID'] ?? null;

	if ( ! is_array($childTemplates) ) {
		return tr("Something really went wrong here");
	}

	$type = $rename === "true" ? "second" : "default";
	$branchDefault = $template['BranchDefault'] ?? null;
	$defaultTag = $branchDefault ? $branchDefault : "latest";

	/* Defense-in-depth: escape path and label on emit so a stray quote in feed
	   data can't break the data-xml attribute or inject markup into the cell.
	   $description is treated as pre-built HTML — caller is responsible for
	   escaping any user-controlled fragments inside it (the only such fragment
	   today is the default-tag span built with $safeDefaultTag below). */
	$buildRow = function($path, $label, $descriptionHtml) use ($type) {
		$safePath = htmlspecialchars((string)$path, ENT_QUOTES, 'UTF-8');
		$safeLabel = htmlspecialchars((string)$label, ENT_QUOTES, 'UTF-8');
		return "<tr>"
			. "<td>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</td>"
			. "<td><span class='xmlInstall ca_normal' role='button' tabindex='0' data-type='$type' data-xml='$safePath'>$safeLabel</span></td>"
			. "<td><span class='xmlInstall ca_normal' role='button' tabindex='0' data-type='$type' data-xml='$safePath'>$descriptionHtml</span></td>"
			. "</tr>";
	};

	$rows = [];
	$safeDefaultTag = htmlspecialchars((string)$defaultTag, ENT_QUOTES, 'UTF-8');
	$rows[] = $buildRow(
		$template['Path'],
		"Default",
		tr("Install Using The Template's Default Tag") . " (<span class='ca_bold'>:$safeDefaultTag</span>)"
	);

	$defaultTagDescription = $template['DefaultTagDescription'] ?? null;
	if ( $defaultTagDescription && ! is_array($defaultTagDescription) ) {
		$safeDesc = htmlspecialchars((string)$defaultTagDescription, ENT_QUOTES, 'UTF-8');
		$rows[] = "<tr><td></td><td></td><td>$safeDesc</td></tr>";
	}

	foreach ($childTemplates as $child) {
		if ( ! isset($templates[$child]) ) {
			continue;
		}

		$childTemplate = $templates[$child];
		$rows[] = $buildRow(
			$childTemplate['Path'] ?? "",
			$childTemplate['BranchName'] ?? "",
			htmlspecialchars((string)($childTemplate['BranchDescription'] ?? ""), ENT_QUOTES, 'UTF-8')
		);
	}

	return "<table class='caBranchChooser'>" . implode("", $rows) . "</table>";
}
/**
 * Echo the POST-response payload as JSON (or raw string) and flush.
 *
 * For arrays, sets the Content-Type header and merges $GLOBALS['script'] into
 * the payload. For non-arrays the value is echoed verbatim. Always flushes.
 *
 * @param  array<string,mixed>|string  $retArray
 * @return void
 */
function postReturn($retArray) {
	if (is_array($retArray)) {
		if ( isset($GLOBALS['script']) )
			$retArray['globalScript'] = $GLOBALS['script'];

		ob_start();
		ob_clean();
		header_remove();
		header('Content-Type: application/json; charset=utf-8');
		echo json_encode($retArray);
	}	else
		echo $retArray;
	flush();
	debug("POST RETURN ({$_POST['action']})");
	debug("POST RETURN Memory Usage:".round(memory_get_usage()/1048576,2)." MB");
}
####################################
# Translation backwards compatible #
####################################
if ( ! function_exists("tr") ) {
	/**
	 * Backwards-compatible translation wrapper.
	 *
	 * Calls gettext-style _() and escapes embedded quotes for HTML-attribute
	 * safety. Falls back to the original string when no translation exists.
	 *
	 * @param  string  $string
	 * @param  int     $options  Passed through to the underlying translator.
	 * @return string
	 */
	function tr($string,$options=-1) {
		// dynamix _() runs trim() on its argument immediately, which TypeErrors
		// on an array and deprecation-warns on null under PHP 8. Coerce scalars
		// to string and collapse anything else to empty so a stray non-string
		// (eg. a malformed feed field) can never fatal in the translator.
		if ( ! is_string($string) )
			$string = is_scalar($string) ? (string)$string : "";
		$translated = _($string,$options);
		if ( ! trim($translated) )
			$translated = $string;

		if ( $translated == $string )
			return $string;

		$translated =  str_replace(['"',"'"],["&#34;","&#39;"],$translated);

		return $translated;
	}
}
/**
 * Determine whether an installed language pack has an update available.
 *
 * Compares the installed lang-<code>.xml Version against the feed template's
 * Version and against any /tmp/plugins/ stage file.
 *
 * @param  array<string,mixed>  $template
 * @return bool
 */
function languageCheck($template) {

	if ( ! $template['LanguageURL'] ) return false;

	$countryCode = $template['LanguagePack'];
	$installedLanguage = CA_PATHS['installedLanguages']."/lang-$countryCode.xml";
	$dynamixUpdate = CA_PATHS['dynamixUpdates']."/lang-$countryCode.xml";
	if ( ! is_file($installedLanguage) )
		return false;

	$OSupdates = readXmlFile($dynamixUpdate,true);   // Because the OS might check for an update before the feed
	if ( ! $OSupdates ) {
		$OSupdates = [];
		$OSupdates['Version'] = "1900.01.01";
	}

	$xmlFile = readXmlFile($installedLanguage,true);

	if ( !$xmlFile['Version'] ) return false;
	return (strcmp((string)($template['Version'] ?? ''),$xmlFile['Version']) > 0) || (strcmp($OSupdates['Version'],$xmlFile['Version']) > 0);
}
/**
 * Serialize an associative array (with optional one-level sections) to INI on disk.
 *
 * Values are written wrapped in double quotes. Sections are emitted as
 * [section] headers. Uses ca_file_put_contents() with LOCK_EX.
 *
 * @param  string                                      $file
 * @param  array<string,string|array<string,string>>   $array
 * @return void
 */
function write_ini_file($file,$array) {
	$res = [];
	foreach($array as $key => $val) {
		if(is_array($val)) {
			$res[] = "[$key]";
			foreach($val as $skey => $sval)
				$res[] = $skey.'="'.caIniScalar((string)$sval).'"';
		}
		else
			$res[] = $key.'="'.caIniScalar((string)$val).'"';
	}
	$contents = implode("\r\n", $res);
	ca_file_put_contents($file,$contents,LOCK_EX);
}
/**
 * Read (and cache) the list of currently installed containers with their template info.
 *
 * On first call (or when $force is true) re-queries DockerTemplates +
 * DockerClient and persists to CA_PATHS['info']. Subsequent calls return the
 * cached JSON.
 *
 * @param  bool  $force  Bypass the on-disk cache and re-query.
 * @return array<int,array<string,mixed>>
 */
/**
 * Delete the on-disk getAllInfo() cache file. Call at every point where the
 * container fleet (or any field getAllInfo merges in — running state, url,
 * tailscale url, template path) is about to change or is suspected to have
 * changed: install / uninstall / update, edit, language switch, returning
 * from a CA child page, save/restore-state, init paths without a feed update,
 * etc. The next getAllInfo() call rebuilds from live state.
 *
 * @return void
 */
function caDropInfoCache(): void {
	@unlink(CA_PATHS['info']);
}

function getAllInfo($force=false) {
	global $DockerTemplates, $DockerClient;

	$containers = readJsonFile(CA_PATHS['info']);
	// Normalize a corrupt cache (readJsonFile can decode a scalar) to [] right
	// here, before the refresh decision. Otherwise a truthy scalar leaves both
	// empty() and the refresh path false, so we would return [] on every
	// non-forced call without ever rebuilding from Docker.
	if ( ! is_array($containers) ) {
		$containers = [];
	}

	if ( $force || empty($containers) ) {
		if ( caIsDockerRunning() ) {
			$info = $DockerTemplates->getAllInfo(false,true,true);
			$containers = $DockerClient->getDockerContainers();
			foreach ($containers as &$container) {
				$container['running'] = $info[$container['Name']]['running'] ?? null;
				$container['url'] = $info[$container['Name']]['url'] ?? null;
				$container['TSurl'] = $info[$container['Name']]['TSurl'] ?? null;
				$container['template'] = $info[$container['Name']]['template'] ?? null;
			}
		}
		debug("Forced info update");
		writeJsonFile(CA_PATHS['info'],$containers);
	} else {
		debug("Cached info update");
	}
	// $containers is guaranteed an array here (normalized above; the refresh
	// branch reassigns it from getDockerContainers()), so callers with typed
	// array $info params never receive a scalar.
	return $containers;
}

/**
 * Append a timestamped debug line to the CA log file.
 *
 * Just creates the log dir/file if missing and appends the line. The
 * environment metadata header lives in its own file now (see caWriteDebugInfo),
 * which the debugging zip bundles alongside the log.
 *
 * @param  string  $str
 * @return void
 */
function debug($str) {

	if ( ! is_file(CA_PATHS['logging']) ) {
		@mkdir(CA_PATHS['CA_logs']);
		touch(CA_PATHS['logging']);
	}
	@file_put_contents(CA_PATHS['logging'],date('Y-m-d H:i:s')."  $str\n",FILE_APPEND); //don't run through CA wrapper as this is non-critical
}

/**
 * Write the CA environment snapshot (version, Unraid version, ca.md5 check,
 * locale, settings, php-error flag) to its own file (CA_PATHS['caInfo']).
 *
 * Called when the debugging zip is built so the snapshot is always current and
 * the running log stays clean of the boilerplate header.
 *
 * @return void
 */
function caWriteDebugInfo() {
	if ( ! isset($GLOBALS['caSettings']) )
		getSettings();

	@mkdir(CA_PATHS['CA_logs']);

	$caVersion = ca_plugin("version","/var/log/plugins/community.applications.plg");
	$lingo     = $_SESSION['locale'] ?? "en_US";
	$phpErrors = @parse_ini_file(CA_PATHS['phpErrorSettings']);

	$info  = "Community Applications Version: $caVersion\n";
	$info .= "Unraid version: {$GLOBALS['caSettings']['unRaidVersion']}\n";
	$info .= "MD5's: \n".shell_exec("cd /usr/local/emhttp/plugins/community.applications && md5sum -c ca.md5")."\n";
	$info .= "Language: $lingo\n";
	$info .= "Settings:\n".print_r($GLOBALS['caSettings'],true)."\n";
	if (boolval($phpErrors['display_errors']??false))
		$info .= "PHP errors set to be displayed!\n";

	ca_file_put_contents(CA_PATHS['caInfo'],$info);
}

/**
 * Normalize a port-config Mode (or a docker Ports Type) to a transport protocol.
 *
 * Returns "udp" only for an explicit udp, otherwise "tcp". Host-port conflicts
 * are per protocol, so tcp/8080 and udp/8080 are distinct bindings.
 *
 * @param  mixed $mode
 * @return string  "tcp" or "udp"
 */
function caPortProto($mode): string {
	return strtolower(trim((string)$mode)) === "udp" ? "udp" : "tcp";
}

/**
 * Build a lookup of taken host bindings keyed as "port/proto".
 *
 * Accepts a list whose entries are already "port/proto" (from getPortsInUse /
 * getStoppedBridgePorts) or bare port numbers (defaulted to tcp).
 *
 * @param  array<int,int|string> $portsInUse
 * @return array<string,bool>
 */
function caBuildTakenPorts(array $portsInUse): array {
	$taken = [];
	foreach ($portsInUse as $p) {
		$p = (string)$p;
		if ($p === "") continue;
		if (strpos($p, "/") === false) $p = ((int)$p)."/tcp";
		$taken[$p] = true;
	}
	return $taken;
}

/**
 * True when containers on this Docker network publish host ports.
 *
 * That is the default bridge and every custom network using the bridge driver.
 *
 * @param  mixed $network  Docker network name.
 * @return bool
 */
function caNetworkPublishesPorts($network): bool {
	static $drivers = null;
	if (!is_string($network) || $network === "") return false;
	if (strtolower($network) === "bridge") return true;
	if (in_array($network, ["host","none"], true)) return false;
	$drivers = $drivers ?? DockerUtil::driver();
	return ($drivers[$network] ?? "") === "bridge";
}

/**
 * The network a template asks for: Network, or Networking/Mode from the old format when
 * Network is empty. Unraid's Docker form reads templates the same way.
 *
 * @param  array<string,mixed> $template
 * @return string
 */
function caTemplateNetwork(array $template): string {
	foreach ([$template['Network'] ?? "", $template['Networking']['Mode'] ?? ""] as $network) {
		// A tag with an attribute is read as an array with its text in value.
		if (is_array($network)) $network = $network['value'] ?? "";
		if (is_string($network) && $network !== "") return $network;
	}
	return "";
}

/**
 * Explain why Unraid's Docker form cannot use a template's network.
 *
 * The form only accepts Docker's own networks, and selects none for any other name.
 * A network shared with another container (container:NAME) needs a container with
 * that exact name.
 *
 * @param  mixed $network  Network from the template.
 * @return string  Translated HTML, or "" when the network can be used.
 */
function caMissingNetworkNote($network): string {
	global $DockerClient;
	if (!is_string($network) || in_array(strtolower($network), ["","bridge","host","none"], true)) return "";
	if (preg_match('/^container:(.+)/', $network, $match)) {
		if (in_array($match[1], array_column($DockerClient->getDockerContainers(), 'Name'), true)) return "";
		$name = $match[1];
		$note = tr('This app uses the network of container <strong>%s</strong>, which is not installed. To share its network, install that container first.');
	} else {
		if (in_array($network, DockerUtil::custom(), true)) return "";
		$name = $network;
		$note = tr('Network <strong>%s</strong> is not available on this server.');
	}
	return sprintf($note, htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
}

/**
 * True when CA can offer to create a missing network with "docker network create".
 *
 * Not for shared container networks, or for names that belong to a server interface
 * (br0, eth0.20, wg0), because Unraid creates those itself. Not for upper case names
 * either: Unraid lower cases the name when it starts the container.
 *
 * @param  mixed $network  Network from the template.
 * @return bool
 */
function caCanCreateNetwork($network): bool {
	if (!is_string($network) || !preg_match('/^[a-z0-9][a-z0-9_.-]*$/D', $network)) return false;
	if (in_array($network, ["bridge","host","none","default","container"], true)) return false;
	if (preg_match('/^(br|bond|eth|wlan|wg|docker|virbr)[0-9]+(\.[0-9]+)?$/D', $network)) return false;
	if (file_exists("/sys/class/net/$network")) return false;
	// Docker always has the bridge network, so without it Docker did not answer.
	$drivers = DockerUtil::driver();
	return isset($drivers['bridge']) && !isset($drivers[$network]);
}

/**
 * Value of a Docker option in a template's extra parameters, or "".
 *
 * @param  array<string,mixed> $template
 * @param  string              $option  Option name without the dashes, as a regular expression.
 * @return string
 */
function caExtraParameter(array $template, string $option): string {
	$params = $template['ExtraParams'] ?? "";
	// The first part skips other quoted values, such as a label, whose text is not an option.
	$pattern = '/(?:"(?:\\\\.|[^"\\\\])*"|\'[^\']*\')(*SKIP)(*FAIL)|(?<!\S)--'.$option.'(?:=|\s+)([\'"]?)([^\s\'"]+)\1/';
	return is_string($params) && preg_match($pattern, $params, $match) ? $match[2] : "";
}

/**
 * The network Docker uses when a saved template is installed without the form.
 *
 * Unraid's Docker manager ignores the template's network when the extra parameters
 * have --net or --network, whose value is a name or a list such as name=foo,ip=1.2.3.4.
 *
 * @param  array<string,mixed> $template
 * @return string
 */
function caInstallNetwork(array $template): string {
	$network = caExtraParameter($template, 'net(?:work)?');
	if ($network === "") return caTemplateNetwork($template);
	if (strpos($network, "=") !== false) $network = preg_match('/(?:^|,)name=([^,]+)/', $network, $name) ? $name[1] : "";
	return $network === "default" ? "bridge" : $network;
}

/**
 * Explain that the network set in a template's extra parameters is not available.
 *
 * Docker uses that network instead of the one in the form, so the form cannot fix it.
 *
 * @param  array<string,mixed> $template
 * @return string  Translated HTML, or "" when there is nothing to report.
 */
function caExtraNetworkNote(array $template): string {
	if (caExtraParameter($template, 'net(?:work)?') === "") return "";
	$note = caMissingNetworkNote(caInstallNetwork($template));
	return $note === "" ? "" : $note." ".tr('This network is set in Extra Parameters. To use another network, change it there.');
}

/**
 * The container whose network a saved template shares, or "".
 *
 * @param  array<string,mixed> $template
 * @return string
 */
function caTemplateNetworkContainer(array $template): string {
	return preg_match('/^container:(.+)/', caInstallNetwork($template), $match) ? $match[1] : "";
}

/**
 * Put the containers whose network others in the batch share ahead of everything else.
 *
 * The rest of the batch keeps its order.
 *
 * @param  array<string,array<string,mixed>> $templates  Saved templates keyed by container name.
 * @return array<int,string>
 */
function caNetworkContainersFirst(array $templates): array {
	$first = [];
	foreach ($templates as $template) {
		// Walk up in case the shared container shares a network too. A loop stops at a repeat.
		$chain = [];
		$parent = caTemplateNetworkContainer($template);
		while (isset($templates[$parent]) && !in_array($parent, $chain, true)) {
			array_unshift($chain, $parent);
			$parent = caTemplateNetworkContainer($templates[$parent]);
		}
		$first = array_merge($first, $chain);
	}
	return array_map('strval', array_values(array_unique(array_merge($first, array_keys($templates)))));
}

/**
 * Networks a saved template needs that are not available on this server.
 *
 * An additional network that CA cannot create is left out: Unraid installs the app
 * without it and says so in its log.
 *
 * @param  array<string,mixed> $template
 * @param  array<int,string>   $installing  Containers the same batch installs before this one.
 * @return array<string,bool>  Whether CA can create the network, keyed by network.
 */
function caMissingTemplateNetworks(array $template, array $installing = []): array {
	$missing = [];
	$network = caInstallNetwork($template);
	$shared = in_array(caTemplateNetworkContainer($template), $installing, true);
	if (!$shared && caMissingNetworkNote($network) !== "") {
		// Docker only accepts a fixed IP on a network with a chosen subnet, which CA cannot know.
		$fixedIP = !empty($template['MyIP']) || caExtraParameter($template, 'ip6?') !== ""
			|| preg_match('/(?:^|,)ip6?=/', caExtraParameter($template, 'net(?:work)?'));
		$missing[$network] = !$fixedIP && caCanCreateNetwork($network);
	}
	$extra = $template['ExtraNetworks'] ?? "";
	foreach (is_string($extra) ? preg_split('/[\s,]+/', $extra, -1, PREG_SPLIT_NO_EMPTY) : [] as $network) {
		if (!isset($missing[$network]) && caCanCreateNetwork($network)) $missing[$network] = true;
	}
	return $missing;
}

/**
 * Bump any host port in a bridge-network template that's already in use to a free port.
 *
 * Edits $template in place. Treats $portsInUse (and any port assigned earlier
 * within this same template) as "taken", per protocol; searches for a free port
 * (wrapping past 65535 to 1) or gives up after the full range. No-op for
 * non-bridge networks since host ports don't apply there.
 *
 * @param  array<string,mixed>     $template     Modified by reference.
 * @param  array<int,int|string>   $portsInUse   Bindings already taken ("port/proto" or bare port).
 * @return array<int,array{from:int,to:int,label:string}>  Each host port that was remapped, old -> new.
 */
function adjustTemplatePorts(array &$template, array $portsInUse): array {
	$changes = [];
	if (!isset($template['Config'])) return $changes;
	if (!caNetworkPublishesPorts(caTemplateNetwork($template))) return $changes;

	if (isset($template['Config']['@attributes'])) {
		$template['Config'] = [$template['Config']];
	}
	if (!is_array($template['Config'])) return $changes;

	$taken = caBuildTakenPorts($portsInUse);

	foreach ($template['Config'] as &$config) {
		if (!is_array($config) || ($config['@attributes']['Type'] ?? null) !== 'Port') continue;
		$current = (int)($config['value'] ?: ($config['@attributes']['Default'] ?? 0));
		if ($current <= 0 || $current > 65535) continue;
		$proto = caPortProto($config['@attributes']['Mode'] ?? "");
		if (!isset($taken[$current."/".$proto])) {
			$taken[$current."/".$proto] = true;
			continue;
		}
		// Conflict for this protocol: find the next free host port, wrapping past
		// 65535 back to 1 so a busy upper range still resolves before giving up.
		$candidate = $current;
		$found = false;
		for ($i = 0; $i < 65535; $i++) {
			$candidate = ($candidate % 65535) + 1;
			if (!isset($taken[$candidate."/".$proto])) { $found = true; break; }
		}
		if (!$found) continue;
		$taken[$candidate."/".$proto] = true;
		$config['value'] = (string)$candidate;
		// Carry the port's human label so the notice can name what moved. Prefer
		// the config Description, then its Name, then the container Target.
		$label = $config['@attributes']['Description']
			?: ($config['@attributes']['Name'] ?? "")
			?: ($config['@attributes']['Target'] ?? "");
		$changes[] = ['from' => $current, 'to' => $candidate, 'label' => (string)$label];
	}
	unset($config);
	return $changes;
}

/**
 * Detect (read-only) host ports in a bridge template that are already taken.
 *
 * Mirrors adjustTemplatePorts' matching but changes nothing - used on the
 * reinstall path, where we warn about conflicts but must not rewrite the user's
 * saved template. No-op for non-bridge networks.
 *
 * @param  array<string,mixed>     $template
 * @param  array<int,int|string>   $portsInUse
 * @return array<int,array{port:int,label:string}>  Conflicting ports + label.
 */
function findTemplatePortConflicts(array $template, array $portsInUse): array {
	$conflicts = [];
	if (!isset($template['Config'])) return $conflicts;
	if (!caNetworkPublishesPorts(caTemplateNetwork($template))) return $conflicts;

	if (isset($template['Config']['@attributes'])) {
		$template['Config'] = [$template['Config']];
	}
	if (!is_array($template['Config'])) return $conflicts;

	$taken = caBuildTakenPorts($portsInUse);

	foreach ($template['Config'] as $config) {
		if (!is_array($config) || ($config['@attributes']['Type'] ?? null) !== 'Port') continue;
		$current = (int)($config['value'] ?: ($config['@attributes']['Default'] ?? 0));
		if ($current <= 0 || $current > 65535) continue;
		$proto = caPortProto($config['@attributes']['Mode'] ?? "");
		if (!isset($taken[$current."/".$proto])) continue;
		$label = $config['@attributes']['Description']
			?: ($config['@attributes']['Name'] ?? "")
			?: ($config['@attributes']['Target'] ?? "");
		$conflicts[] = ['port' => $current, 'label' => (string)$label];
	}
	return $conflicts;
}

/**
 * Return all host bindings a bridge template would publish, as "port/proto".
 *
 * Used by the multi-install batch check to reserve an accepted app's ports so
 * later apps in the same batch are tested against it. Empty for non-bridge.
 *
 * @param  array<string,mixed> $template
 * @return array<int,string>
 */
function getTemplateBridgePorts(array $template): array {
	$ports = [];
	if (!isset($template['Config'])) return $ports;
	if (!caNetworkPublishesPorts(caTemplateNetwork($template))) return $ports;
	// Unraid only passes ports to Docker for the template's own network, and Docker only publishes them on the one it uses.
	if (!caNetworkPublishesPorts(caInstallNetwork($template))) return $ports;

	if (isset($template['Config']['@attributes'])) {
		$template['Config'] = [$template['Config']];
	}
	if (!is_array($template['Config'])) return $ports;

	foreach ($template['Config'] as $config) {
		if (!is_array($config) || ($config['@attributes']['Type'] ?? null) !== 'Port') continue;
		$p = (int)($config['value'] ?: ($config['@attributes']['Default'] ?? 0));
		if ($p > 0 && $p <= 65535) $ports[] = $p."/".caPortProto($config['@attributes']['Mode'] ?? "");
	}
	return $ports;
}

/**
 * Host ports reserved by installed-but-stopped bridge containers.
 *
 * getPortsInUse() only sees live listeners (lsof), so a container that's
 * installed but not currently running won't show up - yet its mapped host port
 * would collide the moment it starts. Pull those PublicPorts from the docker
 * info list (getAllInfo()) so port auto-adjust steers clear of them too. Only
 * containers on a bridge network, default or custom, publish host ports.
 *
 * @param  array<int,array<string,mixed>> $allInfo  Output of getAllInfo().
 * @return array<int,string|int>
 */
function getStoppedBridgePorts(array $allInfo): array {
	$ports = [];
	foreach ($allInfo as $container) {
		if ($container['Running'] ?? false) continue;
		if (!caNetworkPublishesPorts($container['NetworkMode'] ?? "")) continue;
		$containerPorts = $container['Ports'] ?? [];
		if (!is_array($containerPorts)) continue;
		foreach ($containerPorts as $portInfo) {
			if (!is_array($portInfo)) continue;
			$pub = $portInfo['PublicPort'] ?? null;
			if ($pub !== null && $pub !== "") $ports[] = ((int)$pub)."/".caPortProto($portInfo['Type'] ?? "");
		}
	}
	return $ports;
}

/**
 * Return the list of TCP/UDP ports currently in LISTEN state on routable interfaces.
 *
 * Shells out to `lsof -Pni`, filters out 127.0.0.1 / [::1], and (when the
 * server is configured for management bind) restricts to the configured IPs.
 *
 * @return array<int,string|int>
 */
function getPortsInUse() {
	global $var;

	$addr = null;
	if ( !$var )
		$var = parse_ini_file(CA_PATHS['unRaidVars']);

	$portsInUse = [];
	exec("lsof -Pni|awk '/LISTEN/ && \$9!~/127.0.0.1/ && \$9!~/\\[::1\\]/{print \$9}'|sort -u", $output);

	$bind = $var['BIND_MGT']=='yes';
	$list = is_array($addr) ? array_merge(['*'],$addr) : ['*',$addr];

	foreach ($output as $line) {
		[$ip, $port] = ca_explode(':', $line);
		if ( ! is_numeric($port) ) continue;
		if ( $bind && ! in_array(plain($ip),$list) ) continue;
		// lsof LISTEN sockets are TCP; tag the protocol so tcp/udp pairs on the
		// same host port are treated as distinct bindings downstream.
		$key = ((int)$port)."/tcp";
		if ( ! in_array($key,$portsInUse) ) $portsInUse[] = $key;
	}

	return $portsInUse;
}

/**
 * explode() padded to $count parts (missing segments become empty strings).
 *
 * @param string $split
 * @param string $text
 * @param int $count
 * @return array{0?:string,1?:string}
 */
function ca_explode($split,$text,$count=2) {
	return array_pad(explode($split,$text,$count),$count,'');
}

/**
 * Strip IPv6 brackets from address strings for comparisons.
 *
 * @param string $ip
 * @return string
 */
function plain($ip) {
	return str_replace(['[',']'],'',$ip);
}

/**
 * Return true when either the tailscale or tailscale-preview plugin is installed.
 *
 * @return bool
 */
function isTailScaleInstalled() {
	return is_file("/var/log/plugins/tailscale-preview.plg") || is_file("/var/log/plugins/tailscale.plg");
}

/**
 * Heuristic: false if system date is more than ~30 days before the CA plugin release date.
 *
 * Used when diagnosing failed feed downloads (often bad clock).
 *
 * @return bool
 */
function checkServerDate() {
	$currentDate = strtotime(date("Y-m-d"));
	$caVersion = preg_replace("/[^0-9.]/","",plugin("version","/var/log/plugins/community.applications.plg"));
	if ( ! $caVersion )
		return true;
	$caVersion = str_replace(".","-",$caVersion);
	$caVersion = strtotime($caVersion);

	if ( ($caVersion - $currentDate) > 2592000 ) # 30 Days
		return false;
	else
		return true;
}

/**
 * Convert a youtu.be / youtube.com watch URL into the default thumbnail URL.
 *
 * Returns the original URL untouched if neither pattern matches.
 *
 * @param  string  $url
 * @return string
 */
function getYoutubeThumbnail($url) {
	// Handle youtu.be short URLs
	if (preg_match('/https:\/\/youtu\.be\/([a-zA-Z0-9_-]+)/', $url, $matches)) {
		return 'https://img.youtube.com/vi/' . $matches[1] . '/default.jpg';
	}

	// Handle youtube.com/watch?v= URLs
	if (preg_match('/https:\/\/(?:www\.)?youtube\.com\/watch\?v=([a-zA-Z0-9_-]+)/', $url, $matches)) {
		return 'https://img.youtube.com/vi/' . $matches[1] . '/default.jpg';
	}

	// Return original URL if no match found
	return $url;
}


/**
 * The custom network warning the feed puts in CAComment.
 *
 * @return string
 */
function caNetworkWarning(): string {
	return "This template is set up to use a custom network. You may have to adjust the network or IP address etc to match your system";
}

/**
 * Take the custom network warning out of CAComment and set CustNet to true instead.
 * It is not displayed. The add container page reports a network that is missing.
 *
 * @param  array<string,mixed> $template
 * @return array<string,mixed>
 */
function caRemoveNetworkWarning(array $template): array {
	$comment = $template['CAComment'] ?? null;
	if ( ! is_string($comment) || $comment === "" )
		return $template;

	$comment = preg_replace('/'.preg_quote(caNetworkWarning(),'/').'(\s*\.)?\s*/',"",$comment,-1,$found);
	if ( $found ) {
		$template['CustNet'] = true;
		$template['CAComment'] = trim($comment);
	}
	return $template;
}

/**
 * Fill missing-but-expected keys on a template row with null (for PHP 8 strict array access).
 *
 * Reads from a static $requiredVars list so the cost is paid once per process.
 *
 * @param  array<string,mixed>|mixed  $o
 * @return array<string,mixed>|mixed Unchanged when $o is not an array.
 */
function addMissingVars($o) {
	if (!is_array($o)) {
		return $o;
	}

	// Static array to avoid recreation on each call
	static $requiredVars = [
		'Category', 'CategoryList', 'CABlacklist', 'Blacklist', 'MinVer', 'MaxVer', 'UpdateMinVer',
		'Plugin', 'PluginURL', 'Date', 'Branch', 'OriginalOverview',
		'DateInstalled', 'Config', 'trending', 'CAComment', 'ModeratorComment', 'DeprecatedMaxVer',
		'downloads', 'FirstSeen', 'OriginalDescription', 'Deprecated', 'RecommendedRaw', 'Language',
		'RequiresFile', 'Requires', 'trends', 'Description', 'Overview', 'Repository', 'Tag',
		'CaComment', 'IncompatibleVersion', 'Private', 'BranchName', 'display', 'RepositoryTemplate',
		'bio', 'NoInstall', 'Twitter', 'Discord', 'Reddit', 'Facebook', 'ReadMe',
		'actionCentre', 'SupportLanguage', 'DockerHub', 'Official', 'Removable', 'IconFA',
		'imageNoClick', 'RecommendedDate', 'UpdateAvailable', 'Installed', 'Uninstall',
		'caTemplateExists', 'Support', 'Beta', 'Project', 'Trusted', 'InstallPath', 'LanguagePack',
		'trendDelta', 'RepoTemplate', 'ExtraSearchTerms', 'Icon', 'LanguageDefault',
		'translatedCategories', 'RepoShort', 'LanguageLocal', 'ExtraPriority', 'Registry',
		'caTemplateURL', 'Changes', 'ChangeLogPresent', 'Photo', 'Screenshot', 'Video',
		'RecommendedReason', 'stars', 'LanguageURL', 'LastUpdate', 'RecommendedWho', 'RepoName',
		'SortName', 'ca_fav', 'Pinned'
	];

	// Use array_fill_keys for better performance than foreach loop
	$missingVars = array_diff_key(array_fill_keys($requiredVars, null), $o);

	return $o + $missingVars;
}

/* ============================================================================
   Docker Hub Registry API helpers — fetch image config (ports / volumes / env)
   directly from the v2 registry instead of doing a test `docker pull` + inspect.

   Three-call chain per image (token + manifest + config blob); each tier is
   cached so subsequent installs of the same image hit zero network calls.
   See `convert_docker` in exec.php for the consumer.
   ============================================================================ */

/**
 * Read the user's saved Docker Hub credentials (if any) from
 * `/root/.docker/config.json` and return them as a pre-encoded
 * `base64("user:password")` string suitable for an HTTP Basic header.
 *
 * Mirrors the lookup `dynamix.docker.manager`'s DockerClient::getRegistryAuth()
 * does — Docker stores Hub creds under the legacy `https://index.docker.io/v1/`
 * key inside `auths`. Returns null if the config file is missing, malformed,
 * has no Hub auth entry, or the user is on a credential-helper setup
 * (`credsStore` / `credHelpers`) instead of an inline `auth` blob.
 *
 * Authenticating to the token endpoint with the user's creds gets us a
 * higher Docker Hub pull-rate ceiling (200 manifest pulls / 6h vs the
 * 100/6h anonymous tier) and lets us reach any private repos the user
 * has access to.
 *
 * @return string|null  base64-encoded "user:password" or null.
 */
/**
 * Apply CA's proxy.cfg settings to a curl_setopt_array option bag, if
 * the user has one configured. Mirrors what `download_url()` does — the
 * three Docker Hub helpers below open their own cURL handles so they
 * need the same proxy plumbing or they'd silently bypass it.
 *
 * Honors the `http_proxy` env var as an override (same precedence
 * download_url uses): if env is set, the cfg file is ignored so
 * shell-level routing wins.
 *
 * @param array<int,mixed> &$opts  curl option bag to augment in-place.
 */
function caApplyProxyCfg(array &$opts): void {
	static $proxycfg = null;
	if ($proxycfg === null) {
		$proxycfg = ((!getenv("http_proxy")) && is_file("/boot/config/plugins/community.applications/proxy.cfg"))
			? @parse_ini_file("/boot/config/plugins/community.applications/proxy.cfg")
			: false;
	}
	if (!$proxycfg) return;
	$opts[CURLOPT_PROXY]            = $proxycfg['proxy']           ?? '';
	$opts[CURLOPT_PROXYPORT]        = intval($proxycfg['port']     ?? 0);
	$opts[CURLOPT_HTTPPROXYTUNNEL]  = intval($proxycfg['tunnel']   ?? 0);
}

function caGetDockerHubAuthBlob(): ?string {
	$configPath = '/root/.docker/config.json';
	if (!is_file($configPath)) return null;
	$cfg = json_decode((string)@file_get_contents($configPath), true);
	if (!is_array($cfg)) return null;
	$auth = $cfg['auths']['https://index.docker.io/v1/']['auth'] ?? null;
	if (!is_string($auth) || $auth === '') return null;
	/* Sanity check it's actually `user:password` shape (base64'd) — guards
	   against weird/corrupt config files smuggling junk into our header. */
	$decoded = base64_decode($auth, true);
	if ($decoded === false || strpos($decoded, ':') === false) return null;
	return $auth;
}

/**
 * Cached anonymous-pull token for the Docker Hub registry.
 *
 * Docker Hub's auth service issues scope-bound tokens — one per
 * `repository:{ns}/{repo}:pull` scope. Cached per-scope under tempFiles
 * with the issued expiry so repeated installs from the same repo
 * within the token's lifetime don't burn another auth roundtrip.
 *
 * @param string $repo  e.g. "library/nginx" or "linuxserver/sonarr"
 * @return string|null  Bearer token, or null on auth failure.
 */
function caGetDockerHubToken(string $repo): ?string {
	/* Caching intentionally disabled during dev — testing the auto-config
	   flow needs fresh hits each time. Re-enable by caching to
	   `tempFiles/dockerHubToken-{sha256(repo)}.json` with `expires_at`
	   set from the response's `expires_in` (Docker Hub returns ~5 min).
	   If we re-enable caching, the cache key should also include a hash
	   of the auth blob — a token issued for an authenticated user is NOT
	   interchangeable with one issued anonymously (different rate-limit
	   pools, potentially different scope grants). */
	$url     = 'https://auth.docker.io/token?service=registry.docker.io&scope='.urlencode("repository:$repo:pull");
	$headers = [];
	/* If the user has Docker Hub creds saved (via `docker login` on the
	   server), authenticate the token request with HTTP Basic. Token
	   endpoint accepts the same `user:pass` auth pair the registry
	   `/v2/` endpoints do. Falls back to anonymous when no creds — the
	   server then returns an anon token with the lower rate limit. */
	$authBlob = caGetDockerHubAuthBlob();
	if ($authBlob !== null) {
		$headers[] = 'Authorization: Basic '.$authBlob;
	}
	$opts = [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_CONNECTTIMEOUT => 10,
		CURLOPT_TIMEOUT        => 20,
		CURLOPT_HTTPHEADER     => $headers,
	];
	caApplyProxyCfg($opts);
	$ch = curl_init($url);
	curl_setopt_array($ch, $opts);
	$body = curl_exec($ch);
	$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	if ($code !== 200 || !is_string($body) || $body === '') return null;

	$json = json_decode($body, true);
	if (!is_array($json) || empty($json['token'])) return null;
	return (string)$json['token'];
}

/**
 * Authenticated GET against the Docker Hub v2 registry. Negotiates the
 * Accept header for image manifests + config blobs and decodes JSON.
 *
 * @param string $url
 * @param string $token   Bearer token from caGetDockerHubToken.
 * @param array<int,string> $accept  MIME types to send in Accept.
 * @return array<string,mixed>|null  Decoded JSON body, or null on failure.
 */
function caRegistryGet(string $url, string $token, array $accept): ?array {
	$opts = [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => true,
		CURLOPT_HTTPHEADER     => [
			'Authorization: Bearer '.$token,
			'Accept: '.implode(', ', $accept),
		],
		CURLOPT_CONNECTTIMEOUT => 10,
		CURLOPT_TIMEOUT        => 30,
	];
	caApplyProxyCfg($opts);
	$ch = curl_init($url);
	curl_setopt_array($ch, $opts);
	$body = curl_exec($ch);
	$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	if ($code !== 200 || !is_string($body) || $body === '') return null;
	$json = json_decode($body, true);
	return is_array($json) ? $json : null;
}

/**
 * Fetch and return the OCI image config for a Docker Hub image without
 * pulling any layers. Two-stage: GET the manifest for the requested
 * tag, follow into the platform-specific manifest if it's a multi-arch
 * manifest list, then GET the referenced config blob.
 *
 * The config blob contains:
 *   - config.ExposedPorts — what convert_docker maps to Port entries
 *   - config.Volumes      — declared mount points → Path entries
 *   - config.Env          — default env vars → Variable entries
 *
 * Cached per (repo, tag, arch) in tempFiles for an hour. Image configs
 * are content-addressed (by SHA), so a cached result stays valid until
 * the tag itself gets repointed upstream — the 1h TTL is just a safety
 * cap for that case.
 *
 * @param string  $repo          e.g. "library/nginx", "linuxserver/sonarr"
 * @param string  $tag           defaults to "latest"
 * @param string  $arch          Docker arch name ("amd64", "arm64", "arm/v7").
 *                               Defaults to whatever this Unraid box is.
 * @param string &$resolvedTag   OUT param — receives the tag we ended up
 *                               fetching (same as `$tag` unless the `:latest`
 *                               fallback kicked in). Empty string when the
 *                               function returns null. Used by `convert_docker`
 *                               to write the explicit `repo:tag` back into the
 *                               generated XML so the subsequent `docker pull`
 *                               doesn't 404 against a tag that doesn't exist.
 * @return array<string,mixed>|null  Parsed image config, or null on failure.
 */
function caFetchDockerImageConfig(string $repo, string $tag = 'latest', string $arch = '', string &$resolvedTag = ''): ?array {
	$resolvedTag = '';
	if (strpos($repo, '/') === false) {
		/* Official images live under "library/" on the registry even
		   though the GUI label drops it. */
		$repo = "library/$repo";
	}
	if ($arch === '') {
		$archMap = ['x86_64' => 'amd64', 'aarch64' => 'arm64', 'armv7l' => 'arm/v7'];
		$arch    = $archMap[php_uname('m')] ?? 'amd64';
	}

	/* Caching intentionally disabled during dev — testing the auto-config
	   flow needs fresh hits. Re-enable by writing the parsed config to
	   `tempFiles/dockerImageConfig-{sha256(repo:tag:arch)}.json` and
	   reading it back below if mtime < 1h ago. Config blobs are
	   content-addressed (by digest), so cached results stay valid until
	   the tag itself gets repointed upstream. */
	$token = caGetDockerHubToken($repo);
	if ($token === null) return null;

	$manifestAccept = [
		'application/vnd.docker.distribution.manifest.v2+json',
		'application/vnd.oci.image.manifest.v1+json',
		'application/vnd.docker.distribution.manifest.list.v2+json',
		'application/vnd.oci.image.index.v1+json',
	];

	$manifest = caRegistryGet("https://registry-1.docker.io/v2/$repo/manifests/$tag", $token, $manifestAccept);

	/* `:latest` doesn't exist on every repo — image authors sometimes ship
	   only dated/semver tags (`v1.2.3`, `2024-09-01`, `nightly`, etc.).
	   When the requested tag is `latest` and the manifest fetch fails,
	   fall back to the Hub API's most-recently-updated tag and try that.
	   For any other explicitly-requested tag, treat the failure as final
	   — the caller asked for a specific version, don't substitute one. */
	if (!is_array($manifest) && $tag === 'latest') {
		/* Pass `$arch` so the fallback walks Hub's tag list and stops on
		   the first one that ships the requested architecture, instead
		   of grabbing the globally-freshest tag (which can be a
		   cross-arch / non-linux build and would fail arch validation
		   after a wasted manifest + config blob round-trip). */
		$altTag = caGetMostRecentDockerHubTag($repo, $arch);
		if ($altTag !== null && $altTag !== $tag) {
			$tag      = $altTag;
			$manifest = caRegistryGet("https://registry-1.docker.io/v2/$repo/manifests/$tag", $token, $manifestAccept);
		}
	}
	if (!is_array($manifest)) return null;

	/* Manifest list → follow into the per-arch manifest. The list entries
	   carry a `platform: { architecture, os, variant? }` shape; pick the
	   one matching our arch on linux. */
	if (!empty($manifest['manifests']) && is_array($manifest['manifests'])) {
		$chosen = null;
		foreach ($manifest['manifests'] as $entry) {
			$platform = $entry['platform'] ?? [];
			if (($platform['os'] ?? '') !== 'linux') continue;
			if (($platform['architecture'] ?? '') === $arch) {
				$chosen = $entry;
				break;
			}
		}
		if ($chosen === null || empty($chosen['digest'])) return null;
		$manifest = caRegistryGet("https://registry-1.docker.io/v2/$repo/manifests/".$chosen['digest'], $token, $manifestAccept);
		if (!is_array($manifest)) return null;
	}

	$configDigest = (string)($manifest['config']['digest'] ?? '');
	if ($configDigest === '') return null;

	$config = caRegistryGet(
		"https://registry-1.docker.io/v2/$repo/blobs/$configDigest",
		$token,
		['application/json', 'application/vnd.oci.image.config.v1+json']
	);
	if (!is_array($config)) return null;

	/* For multi-arch images the manifest-list filter above already gates
	   on `platform.architecture`. For single-arch images though the
	   manifest carries no platform info — the architecture lives ONLY
	   in the config blob (`architecture: amd64` top-level field). Verify
	   here so a single-arch i386 / arm64 / etc. image doesn't slip
	   through and seed an Add Container dialog with the wrong arch's
	   ports/env. */
	if (!empty($config['architecture']) && (string)$config['architecture'] !== $arch) {
		return null;
	}

	$resolvedTag = $tag;
	return $config;
}

/**
 * Most-recently-updated tag for a Docker Hub repo, via the Hub web API
 * (NOT the registry — different host, different endpoint, no auth needed
 * for public repos). Used as a fallback when `:latest` doesn't exist
 * upstream.
 *
 * Hub returns tags ordered by `last_updated` descending by default;
 * `page_size=10` is plenty for picking the freshest one and stays under
 * the small-payload bar.
 *
 * @param string $repo  e.g. "linuxserver/sonarr", "library/nginx"
 * @return string|null  Tag name (e.g. "v1.2.3"), or null on lookup failure.
 */
function caGetMostRecentDockerHubTag(string $repo, string $arch = ''): ?string {
	$url  = "https://hub.docker.com/v2/repositories/$repo/tags/?page_size=25&ordering=last_updated";
	$opts = [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => true,
		CURLOPT_CONNECTTIMEOUT => 10,
		CURLOPT_TIMEOUT        => 20,
	];
	caApplyProxyCfg($opts);
	$ch = curl_init($url);
	curl_setopt_array($ch, $opts);
	$body = curl_exec($ch);
	$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	if ($code !== 200 || !is_string($body) || $body === '') return null;
	$json = json_decode($body, true);
	if (!is_array($json) || empty($json['results']) || !is_array($json['results'])) return null;

	foreach ($json['results'] as $entry) {
		$name = (string)($entry['name'] ?? '');
		if ($name === '') continue;
		/* Without an arch hint, the freshest tag wins (legacy behavior). */
		if ($arch === '') return $name;
		/* With an arch hint, walk the tag's per-image platform breakdown
		   (Docker Hub's tag endpoint already carries this metadata) and
		   keep walking the result list until we find a tag that ships
		   the requested arch on linux. Stops us picking a cross-arch
		   tag and then failing arch validation in caFetchDockerImageConfig
		   after a wasted manifest+config fetch round-trip. */
		$images = is_array($entry['images'] ?? null) ? $entry['images'] : [];
		foreach ($images as $img) {
			if ((string)($img['os'] ?? '') !== 'linux') continue;
			if ((string)($img['architecture'] ?? '') === $arch) return $name;
		}
	}
	return null;
}

/**
 * Translate an OCI image config (from `caFetchDockerImageConfig`) into
 * the Config attribute-bag shape that the dockerMan template XML uses
 * — one entry per declared port / mount point / env var, plus the CA
 * marker variable.
 *
 * Skips Docker's automatically-set env vars (HOST_HOSTNAME, HOST_OS,
 * HOST_CONTAINERNAME, TZ, PATH) — they aren't useful to surface in the
 * Add Container dialog.
 *
 * @param array<string,mixed> $imageConfig  Parsed config blob from the registry.
 * @return array<int,array<string,array<string,string>>>  Suitable for $dockerfile['Config'].
 */
function caBuildXmlConfigFromImageConfig(array $imageConfig): array {
	$cfg    = $imageConfig['config'] ?? [];
	$ports  = is_array($cfg['ExposedPorts'] ?? null) ? $cfg['ExposedPorts'] : [];
	$vols   = is_array($cfg['Volumes']      ?? null) ? $cfg['Volumes']      : [];
	$envArr = is_array($cfg['Env']          ?? null) ? $cfg['Env']          : [];

	$Config       = [];
	$defaultvars  = ['HOST_HOSTNAME', 'HOST_OS', 'HOST_CONTAINERNAME', 'TZ', 'PATH'];

	/* Strip characters that aren't legal in XML 1.0 attribute values
	   (NUL, most control chars). Tab / LF / CR are kept since they're
	   the only control chars XML allows. setAttribute() throws on the
	   forbidden ones — silently dropping them keeps a single bogus byte
	   in upstream image config from blowing up the entire install. Also
	   caps value length to a sane ceiling so a maintainer can't paste a
	   megabyte of JSON into an env var and have us round-trip it. */
	$cleanAttr = static function ($v): string {
		$s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$v);
		return mb_substr($s, 0, 4096);
	};

	$portCount = 1;
	foreach (array_keys($ports) as $port) {
		$pp   = explode('/', (string)$port);
		$num  = $pp[0];
		$mode = strtolower((string)($pp[1] ?? 'tcp'));
		/* Validate strictly — Docker spec says port is 1-65535 integer
		   and mode is tcp/udp. Anything else is garbage from a hostile
		   or malformed image config; skip the entry instead of trying
		   to coerce. */
		if (!preg_match('/^\d{1,5}$/', $num)) continue;
		$portNum = (int)$num;
		if ($portNum < 1 || $portNum > 65535) continue;
		if ($mode !== 'tcp' && $mode !== 'udp') $mode = 'tcp';
		$Config[]['@attributes'] = [
			'Name'        => "Container Port $portCount",
			'Type'        => 'Port',
			'Target'      => (string)$portNum,
			'Default'     => (string)$portNum,
			'Mode'        => $mode,
			'Display'     => 'always',
			'Required'    => 'false',
			'Mask'        => 'false',
			'Description' => "Container Port: $portNum",
		];
		$portCount++;
	}

	$pathCount = 1;
	foreach (array_keys($vols) as $vol) {
		$volStr = $cleanAttr($vol);
		/* Skip non-absolute paths and anything carrying shell or
		   path-traversal metacharacters — Docker volumes are always
		   absolute container-side paths, no shell expansion in scope,
		   so the conservative whitelist is fine here. */
		if ($volStr === '' || $volStr[0] !== '/') continue;
		if (preg_match('/[`$;&|<>"\'\\\\\\s]/', $volStr)) continue;
		if (strpos($volStr, '..') !== false) continue;
		$Config[]['@attributes'] = [
			'Name'        => "Container Path $pathCount",
			'Type'        => 'Path',
			'Target'      => $volStr,
			'Default'     => '',
			'Mode'        => 'rw',
			'Display'     => 'always',
			'Required'    => 'false',
			'Mask'        => 'false',
			'Description' => "Container Path: $volStr",
		];
		$pathCount++;
	}

	$varCount = 1;
	foreach ($envArr as $entry) {
		$entry = (string)$entry;
		$eq    = strpos($entry, '=');
		if ($eq === false) continue;
		$name = substr($entry, 0, $eq);
		$val  = substr($entry, $eq + 1);
		/* POSIX env-var name rule — `[A-Z_a-z][A-Z0-9_a-z]*`. Reject
		   anything else outright: legit images don't ship non-conforming
		   names, and accepting them gives a hostile maintainer free
		   rein to stuff arbitrary content into the dockerMan template.
		   Value (right of `=`) stays arbitrary — bash $-expansion etc.
		   is a legitimate runtime concern inside the container, not a
		   host-side injection here. Just strip control bytes + cap
		   length so the XML attribute is well-formed. */
		if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) continue;
		if (in_array($name, $defaultvars, true)) continue;
		$Config[]['@attributes'] = [
			'Name'        => "Container Variable $varCount",
			'Target'      => $name,
			'Type'        => 'Variable',
			'Default'     => $cleanAttr($val),
			'Description' => "Container Variable: $name",
			'Required'    => 'false',
			'Mask'        => 'false',
			'Display'     => 'always',
		];
		$varCount++;
	}

	/* CA marker — same one the test-install path used to drop on the
	   template so it shows up in Action Centre as a CA-converted entry. */
	$Config[]['@attributes'] = [
		'Name'        => 'Community Applications Conversion',
		'Target'      => 'Community_Applications_Conversion',
		'Type'        => 'Variable',
		'Default'     => 'true',
		'Description' => '',
		'Required'    => 'false',
		'Mask'        => 'false',
		'Display'     => 'always',
	];

	return $Config;
}

/**
 * Convert XML to an array. Tags with the same name become a list, and a tag
 * with attributes has the keys "@attributes" and "value". An empty tag is false.
 * The attributes of the root tag are not returned.
 *
 * Based on TypeConverter, Copyright 2006-2012, Miles Johnson
 * http://milesj.me/code/php/type-converter
 * MIT License: http://opensource.org/licenses/mit-license.php
 *
 * @param  string|SimpleXMLElement  $xml
 * @return array<string,mixed>|string|false  False when it is not valid XML.
 */
function xmlToArray($xml) {
	// Without LIBXML_NOCDATA, a tag with only CDATA counts as empty
	if ( is_string($xml) ) $xml = @simplexml_load_string($xml,"SimpleXMLElement",LIBXML_NONET | LIBXML_NOCDATA);
	if ( ! $xml ) return false;
	if ( ! count($xml->children()) ) return (string)$xml;

	$array = [];
	foreach ($xml->children() as $name => $node) {
		if ( count($node->attributes()) ) {
			$data = ["@attributes"=>[],"value"=>count($node->children()) ? xmlToArray($node) : (string)$node];
			foreach ($node->attributes() as $attribute => $value) $data['@attributes'][$attribute] = (string)$value;
		} else
			$data = xmlToArray($node);

		if ( count($xml->{$name}) > 1 )
			$array[$name][] = $data;
		else
			$array[$name] = $data;
	}
	return $array;
}

/**
 * Convert an array to XML text. A list of values becomes tags with the same
 * name. "@attributes" are the attributes of a tag, and "@value" or "@cdata" is
 * its text. A tag or attribute with a name that XML does not allow is left out,
 * and a value that is not text becomes empty.
 *
 * Based on Array2XML by Lalit Patel, rewritten as one function
 * http://www.lalit.org/lab/convert-php-array-to-xml-with-attributes
 * Apache License 2.0: http://www.apache.org/licenses/LICENSE-2.0
 *
 * @param  string           $name    Name of the tag.
 * @param  mixed            $data
 * @param  DOMElement|null  $parent  Only for the calls to itself.
 * @return string|false|null  The XML, or null for the calls to itself.
 */
function arrayToXml($name,$data,$parent=null) {
	$text = function($value) use ($name) {
		if ( is_bool($value) ) return $value ? "true" : "false";
		if ( $value === null || is_scalar($value) ) return (string)$value;
		debug("arrayToXml: left out a value of '$name' that is not text");
		return "";
	};

	if ( $parent )
		$document = $parent->ownerDocument;
	else {
		$parent = $document = new DOMDocument("1.0","UTF-8");
		$document->formatOutput = true;
	}
	try {
		$node = $parent->appendChild($document->createElement($name));
	} catch (Throwable $e) {
		debug("arrayToXml: left out the tag '$name': ".$e->getMessage());
		return null;
	}

	if ( is_array($data) ) {
		foreach ($data['@attributes'] ?? [] as $attribute => $value) {
			try {
				$node->setAttribute($attribute,$text($value));
			} catch (Throwable $e) {
				debug("arrayToXml: left out the attribute '$attribute' of '$name': ".$e->getMessage());
			}
		}
		unset($data['@attributes']);

		if ( isset($data['@value']) )
			$node->appendChild($document->createTextNode($text($data['@value'])));
		elseif ( isset($data['@cdata']) )
			$node->appendChild($document->createCDATASection($text($data['@cdata'])));
		else {
			foreach ($data as $key => $value) {
				$several = is_array($value) && is_numeric(key($value));
				foreach ($several ? $value : [$value] as $one) arrayToXml($key,$one,$node);
			}
		}
	} else
		$node->appendChild($document->createTextNode($text($data)));

	return $parent === $document ? $document->saveXML() : null;
}



/** Check generated XML destinations, including existing parent symlinks. */
function caIsTemplateWritePath(string $path): bool {
	$root = rtrim(CA_PATHS['templates-community'], '/');
	if (strpos($path, $root.'/') !== 0 || strpos($path, "\0") !== false || strpos($path, "\\") !== false) return false;
	$parts = explode('/', substr($path, strlen($root) + 1));
	foreach ($parts as $part) if ($part === '' || $part === '.' || $part === '..') return false;
	if (substr($path, -4) !== '.xml' || is_link($path)) return false;
	$realRoot = realpath($root);
	if ($realRoot === false) return false;
	$parent = dirname($path);
	while (!file_exists($parent) && !is_link($parent)) $parent = dirname($parent);
	$realParent = realpath($parent);
	return $realParent !== false && ($realParent === $realRoot || strpos($realParent, $realRoot.'/') === 0);
}

/** Resolve validated public destinations for individually pinned connection attempts. */
function caPublicConnectTargets(string $url): array {
	if (!caIsPublicHttpUrl($url)) return [];
	$parts = parse_url($url);
	if (!$parts || isset($parts['user']) || isset($parts['pass'])) return [];
	$host = trim($parts['host'], '[]');
	if (filter_var($host, FILTER_VALIDATE_IP)) {
		$addresses = [$host];
	} else {
		// Avoid alternate numeric host syntax and libcurl/DNS parser differences.
		if (!preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/i', $host) || strpos($host, '.') === false) return [];
		$addresses = @gethostbynamel($host) ?: [];
		foreach ((@dns_get_record($host, DNS_AAAA) ?: []) as $record) {
			if (isset($record['ipv6'])) $addresses[] = $record['ipv6'];
		}
	}
	$targets = [];
	foreach (array_unique($addresses) as $address) {
		if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) || caIsPrivateOrLoopbackHost($address)) continue;
		if (strpos($address, ':') === false) {
			$octets = array_map('intval', explode('.', $address));
			if ($octets[0] >= 224 || ($octets[0] === 100 && $octets[1] >= 64 && $octets[1] <= 127)
				|| ($octets[0] === 198 && in_array($octets[1], [18, 19], true))) continue;
		} else {
			// Only global unicast IPv6; exclude mapped/translation/local addresses.
			$packed = inet_pton($address);
			if ((ord($packed[0]) & 0xe0) !== 0x20 || substr($packed, 0, 2) === "\x20\x02"
				|| substr($packed, 0, 4) === "\x20\x01\x00\x00") continue;
			$address = '['.$address.']';
		}
		$port = $parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80);
		$targets[] = $parts['host'].':'.$port.':'.$address.':'.$port;
	}
	return $targets;
}

/** Follow redirects explicitly so each destination is checked BEFORE connecting. */
function caCurlExecPublic(&$ch, array $options, string $url) {
	$deadline = microtime(true) + max(1, (int)($options[CURLOPT_TIMEOUT] ?? 60));
	for ($hop = 0; $hop <= 5; $hop++) {
		$targets = caPublicConnectTargets($url);
		if (!$targets) return false;
		foreach ($targets as $index => $target) {
			$remaining = (int)ceil($deadline - microtime(true));
			if ($remaining <= 0) return false;
			$options[CURLOPT_URL] = $url;
			$options[CURLOPT_FOLLOWLOCATION] = false;
			$options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
			$options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
			// Each candidate is validated and pinned, preserving Host and SNI.
			$options[CURLOPT_CONNECT_TO] = [$target];
			$options[CURLOPT_TIMEOUT] = $remaining;
			$options[CURLOPT_CONNECTTIMEOUT] = max(1, min(30, (int)floor($remaining / (count($targets) - $index))));
			$options[CURLOPT_HTTPPROXYTUNNEL] = true;
			if ($ch && PHP_MAJOR_VERSION < 8) call_user_func('curl_close', $ch);
			$ch = curl_init();
			if (!curl_setopt_array($ch, $options)) return false;
			$body = curl_exec($ch);
			if ($body !== false) break;
			if (!in_array(curl_errno($ch), [CURLE_COULDNT_CONNECT, CURLE_OPERATION_TIMEDOUT, CURLE_SSL_CONNECT_ERROR], true)) return false;
		}
		if ($body === false) return false;
		$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		if (!in_array($status, [301, 302, 303, 307, 308], true)) return $body;
		$url = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
		if ($url === '') return false;
	}
	return false;
}

/** Serialize feed writers; process exit releases flock even after fatal errors. */
function caWithFeedLock(callable $work, float $waitSeconds = 60, string $lockPath = "") {
	$handle = @fopen($lockPath ?: CA_PATHS['gettingTemplates'].'.lock', 'c');
	if (!$handle) return false;
	$deadline = microtime(true) + $waitSeconds;
	try {
		while (!flock($handle, LOCK_EX | LOCK_NB)) {
			if (microtime(true) >= $deadline) return false;
			usleep(100000);
		}
		return $work();
	} finally {
		flock($handle, LOCK_UN);
		fclose($handle);
	}
}


/** Read the build time of the linux/amd64 image addressed by a public registry tag. */
function caRegistryImageBuiltAt($repository) {
	$json = caRegistryImageConfig($repository);
	if ( ! $json || ! isset($json['created']) ) return null;
	return caRegistryCreatedTime($json['created']);
}

/** Read the config of the linux/amd64 image addressed by a public registry tag. */
function caRegistryImageConfig($repository) {
	if ( ! preg_match('#^([a-z0-9.-]+(?::[0-9]{2,5})?)/([a-zA-Z0-9._-]+(?:/[a-zA-Z0-9._-]+)*)(?::([a-zA-Z0-9_][a-zA-Z0-9_.-]{0,127}))?$#', $repository, $parts) )
		return null;
	$host = $parts[1];
	$image = $parts[2];
	$tag = $parts[3] ?? 'latest';
	foreach ( explode('/', $image) as $segment ) {
		if ( $segment === '.' || $segment === '..' ) return null;
	}

	$tokens = [];
	$accept = 'Accept: application/vnd.oci.image.index.v1+json, application/vnd.docker.distribution.manifest.list.v2+json, application/vnd.oci.image.manifest.v1+json, application/vnd.docker.distribution.manifest.v2+json';
	$manifest = caRegistryFetch("https://$host/v2/$image/manifests/".rawurlencode($tag), [$accept], $tokens);
	if ( ! $manifest ) return null;
	$base = caRegistryManifestBase($manifest['url']);
	if ( ! $base ) return null;
	$json = json_decode($manifest['body'], true);
	if ( ! is_array($json) || ($json['schemaVersion'] ?? null) !== 2 ) return null;

	if ( isset($json['manifests']) ) {
		if ( ! is_array($json['manifests']) ) return null;
		$digest = null;
		foreach ( $json['manifests'] as $entry ) {
			if ( ($entry['platform']['os'] ?? null) === 'linux' && ($entry['platform']['architecture'] ?? null) === 'amd64' ) {
				$digest = $entry['digest'] ?? null;
				break;
			}
		}
		if ( ! caRegistryValidDigest($digest) ) return null;
		$manifest = caRegistryFetch("$base/manifests/$digest", [$accept], $tokens);
		if ( ! $manifest || ! caRegistryManifestBase($manifest['url']) ) return null;
		if ( hash('sha256', $manifest['body']) !== substr($digest, 7) ) return null;
		$base = caRegistryManifestBase($manifest['url']);
		$json = json_decode($manifest['body'], true);
		if ( ! is_array($json) || ($json['schemaVersion'] ?? null) !== 2 ) return null;
	}

	$mediaType = $json['config']['mediaType'] ?? null;
	if ( ! in_array($mediaType, ['application/vnd.oci.image.config.v1+json', 'application/vnd.docker.container.image.v1+json'], true) ) return null;
	$digest = $json['config']['digest'] ?? null;
	if ( ! caRegistryValidDigest($digest) ) return null;
	$config = caRegistryFetch("$base/blobs/$digest", [], $tokens);
	if ( ! $config ) return null;
	if ( hash('sha256', $config['body']) !== substr($digest, 7) ) return null;
	$json = json_decode($config['body'], true);
	return is_array($json) ? $json : null;
}

/**
 * Find which GitHub repository a project page or raw file URL belongs to.
 *
 * @param  string $source Template URL
 * @return array{0:string,1:string}|null [owner, repository], or null for any other URL
 */
function caGithubRepository(string $source): ?array {
	$parts = parse_url(trim($source));
	if (!is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)) return null;
	if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) return null;
	$host = strtolower((string)($parts['host'] ?? ''));
	if (!in_array($host, ['github.com', 'www.github.com', 'raw.githubusercontent.com', 'raw.github.com'], true)) return null;
	$segments = explode('/', trim((string)($parts['path'] ?? ''), '/'));
	if (count($segments) < 2) return null;
	$owner = $segments[0];
	$repo = preg_replace('/\.git$/i', '', $segments[1]);
	if (!preg_match('/^[A-Za-z0-9-]{1,39}$/', $owner) || !preg_match('/^[A-Za-z0-9._-]{1,100}$/', $repo)) return null;
	return [$owner, $repo];
}

/**
 * Add the registry host that Docker assumes when an image name has none.
 *
 * @param  string $repository As in the template, such as "nginx" or "ghcr.io/owner/app:tag"
 * @return string
 */
function caRegistryReference(string $repository): string {
	$repository = preg_replace('#^(?:docker\.io|index\.docker\.io|registry-1\.docker\.io|registry\.hub\.docker\.com|hub\.docker\.com)/#', '', trim($repository));
	$parts = explode('/', $repository, 2);
	if (count($parts) === 1) return "registry-1.docker.io/library/$repository";
	if (strpbrk($parts[0], '.:') !== false) return $repository;
	return "registry-1.docker.io/$repository";
}

/**
 * Download the public feed of a GitHub repository's releases or commits page.
 * Used instead of the API, which only allows 60 anonymous requests an hour.
 *
 * @param  string $url
 * @return SimpleXMLElement|false|null False when there is no such page, null
 *         when GitHub could not be reached.
 */
function caGithubFeed(string $url) {
	for ($step = 0; $step < 4; $step++) {
		$response = caRegistryHttp($url, ["User-Agent: CommunityApplications"]);
		if (!$response) return null;
		if (!in_array($response['status'], [301, 302, 307, 308], true)) break;
		// A renamed repository. A private one redirects to the login page.
		$url = (string)$response['redirect'];
		if (!preg_match('#^https://github\.com/[A-Za-z0-9-]+/[A-Za-z0-9._-]+/(?:releases|commits(?:/[A-Za-z0-9._%/-]+)?)\.atom$#D', $url)) return false;
	}
	if ($response['status'] === 404) return false;
	if ($response['status'] !== 200) return null;
	return @simplexml_load_string($response['body'], "SimpleXMLElement", LIBXML_NONET) ?: null;
}

/**
 * Download the newest releases of a GitHub repository.
 *
 * @param  string $owner
 * @param  string $repo
 * @return array<int,array<string,mixed>>|null Empty when there are no release
 *         notes, null when GitHub could not be reached.
 */
function caGithubReleases(string $owner, string $repo): ?array {
	$feed = caGithubFeed("https://github.com/$owner/$repo/releases.atom");
	if ($feed === null) return null;
	if ($feed === false) return [];
	$releases = [];
	$hasNotes = false;
	foreach ($feed->entry as $entry) {
		$html = trim((string)$entry->content);
		$text = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		if ($text === "" || $text === "No content.") continue;
		// A plain tag is listed with its commit message, often just "v1.2.3".
		if (strlen($text) >= 60 && !preg_match('/^Merge (?:pull request|branch|tag|remote-tracking) /', $text)) $hasNotes = true;
		// The feed signs the addresses of uploaded pictures for five minutes only. These are the permanent ones.
		$html = preg_replace('#https://(?:private|secured)-user-images\.githubusercontent\.com/\d+/\d+-([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})\.\w+\?[^"\'\s<>]*#i', 'https://github.com/user-attachments/assets/$1', $html);
		$releases[] = [
			'title' => trim((string)$entry->title),
			'url'   => (string)$entry->link['href'],
			'time'  => (int)strtotime((string)$entry->updated),
			'html'  => $html,
		];
	}
	return $hasNotes ? $releases : [];
}

/**
 * Download the latest 100 commits of a GitHub repository, the most that the API
 * returns at once.
 *
 * @param  string $source "owner/repo"
 * @param  string $branch Empty for the default branch
 * @return array<int,array<string,mixed>>|false|null False when there is no such
 *         repository or branch, null when the API could not be used, such as
 *         after its 60 anonymous requests an hour.
 */
function caGithubApiCommits(string $source, string $branch) {
	$url = "https://api.github.com/repos/$source/commits?per_page=100" . ($branch === "" ? "" : "&sha=" . rawurlencode($branch));
	for ($step = 0; $step < 4; $step++) {
		$response = caRegistryHttp($url, ["User-Agent: CommunityApplications", "Accept: application/vnd.github+json"], 4194304);
		if (!$response) return null;
		if (!in_array($response['status'], [301, 302, 307, 308], true)) break;
		// A renamed repository.
		$url = (string)$response['redirect'];
		if (strpos($url, "https://api.github.com/") !== 0) return null;
	}
	if ($response['status'] === 404) return false;
	$json = $response['status'] === 200 ? json_decode($response['body'], true) : null;
	if (!is_array($json)) return null;
	$commits = [];
	foreach ($json as $entry) {
		$commit = $entry['commit'] ?? null;
		if (!is_array($commit)) continue;
		$commits[] = [
			'message' => (string)($commit['message'] ?? ""),
			'author'  => (string)($entry['author']['login'] ?? $commit['author']['name'] ?? ""),
			'url'     => (string)($entry['html_url'] ?? ""),
			'time'    => (int)strtotime((string)($commit['committer']['date'] ?? "")),
		];
	}
	return $commits;
}

/**
 * Download the latest 20 commits of a GitHub repository from its public feed,
 * which has no hourly limit. Same parameters and result as caGithubApiCommits.
 *
 * @param  string $source
 * @param  string $branch
 * @return array<int,array<string,mixed>>|false|null
 */
function caGithubFeedCommits(string $source, string $branch) {
	$feed = caGithubFeed("https://github.com/$source/commits" . ($branch === "" ? "" : "/$branch") . ".atom");
	if (!$feed) return $feed;
	$commits = [];
	foreach ($feed->entry as $entry) {
		$commits[] = [
			'message' => html_entity_decode(strip_tags((string)$entry->content), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
			'author'  => trim((string)$entry->author->name),
			'url'     => (string)$entry->link['href'],
			'time'    => (int)strtotime((string)$entry->updated),
		];
	}
	return $commits;
}

/**
 * Get the latest commits of the GitHub repository that a plugin is hosted in,
 * on the branch its .plg comes from, or else the default branch.
 *
 * Cached like the release notes, including when nothing was found.
 *
 * @param  string $pluginURL
 * @return array{source:string,url:string,commits:array<int,array<string,mixed>>}|null
 */
function caPluginCommits(string $pluginURL): ?array {
	$github = caGithubRepository($pluginURL);
	if (!$github) return null;
	$source = implode("/", $github);

	// raw.githubusercontent.com/owner/repo/branch/file or github.com/owner/repo/raw/branch/file
	$path = explode('/', trim((string)parse_url(trim($pluginURL), PHP_URL_PATH), '/'));
	$ref = array_slice($path, 2);
	if (stripos((string)parse_url(trim($pluginURL), PHP_URL_HOST), "raw.") !== 0) {
		$ref = in_array($ref[0] ?? "", ['raw', 'blob'], true) ? array_slice($ref, 1) : [];
	}
	if (($ref[0] ?? "") === "refs") $ref = array_slice($ref, 2);
	// A branch name can contain slashes, so only GitHub knows where it ends and the folder starts.
	$folder = implode("/", array_slice($ref, 0, -1));
	$branch = explode("/", $folder)[0];
	if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]*$/D', $branch)) $branch = "";
	if (!preg_match('#^[A-Za-z0-9_][A-Za-z0-9._-]*(?:/[A-Za-z0-9_][A-Za-z0-9._-]*)*$#D', $folder)) $folder = $branch;

	$cachePath = CA_PATHS['templates-community'] . "/commit-history-" . hash("sha256", strtolower($source) . "|$folder") . ".json";
	if (is_file($cachePath)) {
		$cached = json_decode((string)@file_get_contents($cachePath), true);
		if (is_array($cached)) return $cached ?: null;
	}

	$commits = null;
	foreach (['caGithubApiCommits', 'caGithubFeedCommits'] as $download) {
		$commits = $download($source, $branch);
		if ($commits === false && $branch !== "") {
			// The feed finds the branch at the start of a path, and does not count toward the API limit.
			$feed = $branch === $folder ? null : caGithubFeed("https://github.com/$source/commits/$folder.atom");
			$found = $feed ? (string)substr(strrchr((string)$feed->title, ":"), 1) : "";
			$branch = $found !== "" && strpos("$folder/", "$found/") === 0 ? $found : "";
			$commits = $download($source, $branch);
		}
		// Only a failed API request is worth asking the feed about.
		if ($commits !== null) break;
	}
	$commits = array_map(static function ($commit) {
		$lines = explode("\n", trim($commit['message']), 2);
		unset($commit['message']);
		return ['title' => trim($lines[0]), 'body' => trim($lines[1] ?? "")] + $commit;
	}, $commits ?: []);
	$page = "https://github.com/$source/commits";
	$result = $commits ? ['source' => $source, 'url' => $branch === "" ? $page : "$page/$branch", 'commits' => $commits] : [];
	$json = json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE);
	ca_file_put_contents($cachePath, $json);
	return $result ?: null;
}

/**
 * Whether a template's Project is likely the project of its image. Helper
 * containers, such as a database, often name the app that they belong to.
 *
 * @param  string $repository Image name
 * @param  array  $github     [owner, repo] of the Project
 * @return bool
 */
function caProjectMatchesImage(string $repository, array $github): bool {
	$normal = static function ($name) {
		return preg_replace('/[^a-z0-9]/', '', strtolower($name));
	};
	$image = preg_replace('#^[^/]+/|@.*$|:[^/]*$#', '', caRegistryReference($repository));
	$parts = array_map($normal, explode('/', $image));
	$names = array_map($normal, $github);
	if ($parts[0] === 'library') return $names[1] === ($parts[1] ?? "");
	if ($parts[0] === $names[0]) return true;
	foreach ($parts as $part) {
		foreach ($names as $name) {
			if (min(strlen($part), strlen($name)) >= 3 && (strpos($part, $name) !== false || strpos($name, $part) !== false)) return true;
		}
	}
	return false;
}

/**
 * Find the release notes for a container image.
 *
 * Registries do not store a change log. The notes are on the GitHub repository
 * that the image is built from: the template's Project, or else the one named
 * in the image's own labels. Project goes first because reading an image on
 * Docker Hub counts towards the user's pull limit.
 *
 * Results are cached beside the other sidebar sources until the next appfeed
 * refresh. So are failed lookups, to not use up registry limits on retries.
 *
 * @param  string $repository Image, as in the template
 * @param  string $project    The template's Project URL
 * @return array{source:string,releases:array<int,array<string,mixed>>}|null
 */
function caContainerReleases(string $repository, string $project): ?array {
	$cachePath = CA_PATHS['templates-community'] . "/releases-" . hash("sha256", "$repository|$project") . ".json";
	if (is_file($cachePath)) {
		$cached = json_decode((string)@file_get_contents($cachePath), true);
		if (is_array($cached)) return $cached ?: null;
	}

	$tried = "";
	foreach (['project', 'image'] as $from) {
		if ($from === 'project') {
			$github = caGithubRepository($project);
			if ($github && !caProjectMatchesImage($repository, $github)) $github = null;
		} else {
			$config = caRegistryImageConfig(caRegistryReference($repository));
			if (!$config) break;
			$labels = $config['config']['Labels'] ?? null;
			$source = is_array($labels) ? ($labels['org.opencontainers.image.source'] ?? $labels['org.label-schema.vcs-url'] ?? "") : "";
			$github = is_string($source) ? caGithubRepository($source) : null;
			// An image without labels of its own has those of its base image.
			if ($github && preg_match('/base-?image/i', $github[1]) && !preg_match('/base-?image/i', $repository)) $github = null;
		}
		if (!$github) continue;
		$name = implode("/", $github);
		if (strcasecmp($name, $tried) === 0) continue;
		$tried = $name;
		$releases = caGithubReleases($github[0], $github[1]);
		// GitHub is not reachable, so the image's label would not help either.
		if ($releases === null) break;
		if ($releases) {
			$result = ['source' => $name, 'releases' => $releases];
			$json = json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE);
			ca_file_put_contents($cachePath, $json);
			return $result;
		}
	}
	$json = "[]";
	ca_file_put_contents($cachePath, $json);
	return null;
}

function caRegistryValidDigest($digest) {
	return is_string($digest) && preg_match('/^sha256:[a-f0-9]{64}$/', $digest);
}

function caRegistryManifestBase($url) {
	$parts = parse_url($url);
	if ( ! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || ! isset($parts['host'])
				|| ! preg_match('#^/v2/([a-zA-Z0-9._-]+(?:/[a-zA-Z0-9._-]+)*)/manifests/[^/]+$#', $parts['path'] ?? '', $match) )
		return null;
	$port = isset($parts['port']) ? ':'.$parts['port'] : '';
	return "https://{$parts['host']}$port/v2/{$match[1]}";
}

/** The OCI config field is RFC 3339 text, not an epoch value. */
function caRegistryCreatedTime($created) {
	if ( ! is_string($created) || ! preg_match('/^(\d{4})-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/i', $created, $parts)
				|| ! checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]) )
		return ['status' => 'invalid'];
	try {
		$time = (new DateTimeImmutable($created))->getTimestamp();
	} catch (Exception $e) {
		return ['status' => 'invalid'];
	}
	return ($time > 86400 && $time <= time() + 86400) ? ['status' => 'valid', 'time' => $time] : null;
}

/** GET with registry Bearer challenges and bounded, separately validated redirects. */
function caRegistryFetch($url, $headers, &$tokens) {
	$challenged = [];
	for ( $step = 0; $step < 8; $step++ ) {
		$scope = caRegistryScope($url);
		$parts = parse_url($url);
		if ( ! is_array($parts) ) return null;
		$origin = strtolower(($parts['scheme'] ?? '').'://'.($parts['host'] ?? '')).':'.($parts['port'] ?? 443);
		$key = $origin.'|'.$scope;
		$requestHeaders = $headers;
		if ( $scope && isset($tokens[$key]) ) $requestHeaders[] = 'Authorization: Bearer '.$tokens[$key];
		$response = caRegistryHttp($url, $requestHeaders);
		if ( ! $response ) return null;
		if ( $response['status'] === 200 ) return ['body' => $response['body'], 'url' => $url];
		if ( in_array($response['status'], [301, 302, 303, 307, 308], true) ) {
			$url = $response['redirect'];
			continue;
		}
		if ( $response['status'] !== 401 || ! $scope || isset($challenged[$key]) ) return null;
		$challenged[$key] = true;
		$challenge = caRegistryBearerChallenge($response['auth']);
		if ( ! $challenge ) return null;
		$query = ['scope' => $scope];
		if ( isset($challenge['service']) ) $query['service'] = $challenge['service'];
		$realm = $challenge['realm'];
		$tokenURL = $realm.(strpos($realm, '?') === false ? '?' : '&').http_build_query($query);
		$tokenResponse = caRegistryHttp($tokenURL, []);
		if ( ! $tokenResponse || $tokenResponse['status'] !== 200 ) return null;
		$tokenJson = json_decode($tokenResponse['body'], true);
		$token = $tokenJson['token'] ?? ($tokenJson['access_token'] ?? null);
		if ( ! is_string($token) || ! preg_match('/^[A-Za-z0-9._~+\/-]+={0,2}$/', $token) ) return null;
		$tokens[$key] = $token;
	}
	return null;
}

function caRegistryScope($url) {
	$path = parse_url($url, PHP_URL_PATH);
	if ( ! is_string($path) || ! preg_match('#^/v2/([a-zA-Z0-9._-]+(?:/[a-zA-Z0-9._-]+)*)/(?:manifests|blobs)/[^/]+$#', $path, $parts) )
		return null;
	return 'repository:'.$parts[1].':pull';
}

function caRegistryBearerChallenge($header) {
	if ( ! is_string($header) || ! preg_match('/^Bearer\s+/i', $header) ) return null;
	preg_match_all('/([a-z_]+)="([^"]*)"/i', $header, $matches, PREG_SET_ORDER);
	$fields = [];
	foreach ( $matches as $match ) $fields[strtolower($match[1])] = $match[2];
	if ( empty($fields['realm']) || ! caRegistryPublicTargets($fields['realm']) ) return null;
	if ( isset($fields['service']) && ! preg_match('/^[a-zA-Z0-9._:-]+$/', $fields['service']) ) return null;
	return $fields;
}

/** Resolve and pin public HTTPS destinations before connecting, including redirects. */
function caRegistryPublicTargets($url) {
	$parts = parse_url($url);
	if ( ! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])
				|| isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) ) return [];
	$host = $parts['host'];
	if ( ! preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/i', $host) || strpos($host, '.') === false ) return [];
	$addresses = @gethostbynamel($host) ?: [];
	foreach ( (@dns_get_record($host, DNS_AAAA) ?: []) as $record ) {
		if ( isset($record['ipv6']) ) $addresses[] = $record['ipv6'];
	}
	$targets = [];
	$port = $parts['port'] ?? 443;
	foreach ( array_unique($addresses) as $address ) {
		if ( ! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) ) continue;
		if ( strpos($address, ':') === false ) {
			$octets = array_map('intval', explode('.', $address));
			if ( $octets[0] >= 224 || ($octets[0] === 100 && $octets[1] >= 64 && $octets[1] <= 127)
						|| ($octets[0] === 198 && in_array($octets[1], [18, 19], true)) ) continue;
		} else {
			$packed = inet_pton($address);
			if ( ($packed === false) || (ord($packed[0]) & 0xe0) !== 0x20
						|| substr($packed, 0, 2) === "\x20\x02" || substr($packed, 0, 4) === "\x20\x01\x00\x00" ) continue;
			$address = '['.$address.']';
		}
		$targets[] = "$host:$port:$address:$port";
	}
	return $targets;
}

function caRegistryHttp($url, $headers, $maxBytes = 1048576) {
	$targets = caRegistryPublicTargets($url);
	if ( ! $targets ) return null;
	foreach ( $targets as $target ) {
		$body = '';
		$auth = null;
		$options = [
			CURLOPT_URL => $url,
			CURLOPT_CONNECT_TO => [$target],
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_RETURNTRANSFER => false,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CONNECTTIMEOUT => 8,
			CURLOPT_TIMEOUT => 15,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_HEADERFUNCTION => function($ch, $line) use (&$auth) {
				if ( strpos($line, 'HTTP/') === 0 ) $auth = null;
				if ( stripos($line, 'WWW-Authenticate:') === 0 ) {
					$challenge = trim(substr($line, 17));
					if ( preg_match('/^Bearer\s+/i', $challenge) ) $auth = $challenge;
				}
				return strlen($line);
			},
			CURLOPT_WRITEFUNCTION => function($ch, $chunk) use (&$body, $maxBytes) {
				if ( strlen($body) + strlen($chunk) > $maxBytes ) return 0;
				$body .= $chunk;
				return strlen($chunk);
			}
		];
		if ( function_exists('caApplyProxyCfg') ) {
			caApplyProxyCfg($options);
		} elseif ( ! getenv('http_proxy') && is_file('/boot/config/plugins/community.applications/proxy.cfg') ) {
			$proxy = @parse_ini_file('/boot/config/plugins/community.applications/proxy.cfg');
			if ( $proxy ) {
				$options[CURLOPT_PROXY] = $proxy['proxy'];
				$options[CURLOPT_PROXYPORT] = intval($proxy['port']);
				$options[CURLOPT_HTTPPROXYTUNNEL] = intval($proxy['tunnel']);
			}
		}
		$ch = curl_init();
		curl_setopt_array($ch, $options);
		$ok = curl_exec($ch);
		$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$redirect = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
		$error = curl_errno($ch);
		if ( PHP_MAJOR_VERSION < 8 ) curl_close($ch);
		if ( $ok ) return ['status' => $status, 'body' => $body, 'redirect' => $redirect, 'auth' => $auth];
		if ( ! in_array($error, [CURLE_COULDNT_CONNECT, CURLE_OPERATION_TIMEDOUT, CURLE_SSL_CONNECT_ERROR], true) ) return null;
	}
	return null;
}
