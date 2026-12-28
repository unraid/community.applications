<?php
/* Where the change log and version of a plugin in the sidebar come from.
   Not installed: a download. Installed: the latest of the installed .plg and the one in
   /tmp/plugins, after downloading it to there when the feed has a later version than both. */
require_once __DIR__.'/lib.php';
$root = dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include';
require_once "$root/plugin_identity.php";
$dir = sys_get_temp_dir().'/ca-changelog-'.bin2hex(random_bytes(6));
foreach (['cache', 'tmp', 'installed', 'log'] as $folder) mkdir("$dir/$folder", 0700, true);
register_shutdown_function(static function () use ($dir) { exec('rm -rf '.escapeshellarg($dir)); });
define('CA_PATHS', ['templates-community' => "$dir/cache"]);
$attributeCache = [];
$foundMeanwhile = '';
$saveFails = false;
function caIsPublicHttpUrl($url) { return true; }
function getPost($name, $default) { return $_POST[$name] ?? $default; }
function postReturn($value) { $GLOBALS['returned'] = $value; }
function ca_file_put_contents($path, $content) { $GLOBALS['saves'][] = $path; return $GLOBALS['saveFails'] ? false : file_put_contents($path, $content); }
function dropAttributeCache() { $GLOBALS['attributeCache'] = []; }
// Keeps what this request read, also when another request replaces the file.
function ca_plugin($attribute, $file) {
	$xml = $GLOBALS['attributeCache'][$file] ??= (string)@file_get_contents($file);
	$xml = @simplexml_load_string($xml);
	return $xml && isset($xml[$attribute]) ? (string)$xml[$attribute] : false;
}
function download_url($url, $path) {
	$GLOBALS['downloads'][] = $url;
	$content = @file_get_contents($GLOBALS['dir'].'/log/online');
	if ($content !== false) file_put_contents($path, $content);
	if ($GLOBALS['foundMeanwhile']) { file_put_contents($GLOBALS['dir'].'/tmp/a.plg', plg($GLOBALS['foundMeanwhile'], 'found')); }
	return $content;
}
foreach (['helpers.php' => ['alphaNumeric', 'searchArray', 'checkInstalledPlugin', 'caCacheKeyForUrl', 'caFetchCachedSource', 'caInstalledPluginSource'], 'exec.php' => ['caFetchSidebarSource']] as $file => $names) {
	foreach ($names as $name) {
		if (!preg_match('/^function '.$name.'\(.*?^\}/ms', file_get_contents("$root/$file"), $match)) {
			// Lets the checks run, and fail, on code from before this function.
			if ($name === 'caInstalledPluginSource') continue;
			throw new RuntimeException("Missing production function: $name");
		}
		eval(str_replace(['/tmp/plugins/', '/var/log/plugins/'], ["$dir/tmp/", "$dir/installed/"], $match[0]));
	}
}

const PLUGIN_URL = 'https://raw.githubusercontent.com/ann/plug/main/a.plg';
function plg(string $version, string $from, string $url = PLUGIN_URL): string {
	return "<?xml version='1.0'?>\n<!DOCTYPE PLUGIN [\n<!ENTITY version \"$version\">\n<!ENTITY url \"$url\">\n]>\n<PLUGIN name=\"a\" version=\"&version;\" pluginURL=\"&url;\"><CHANGES>$from</CHANGES></PLUGIN>\n";
}
/* What the sidebar gets: [source and version, downloads, version now in /tmp/plugins].
   Each version is that of the copy in that place, or null for none. $online is what the
   plugin's own URL has. */
function sidebar(string $feed, ?string $installed, ?string $tmp, ?string $online, array $options = []): array {
	global $dir;
	$options += ['kind' => 'changes', 'url' => PLUGIN_URL, 'installedUrl' => $options['url'] ?? PLUGIN_URL, 'time' => '?v=123', 'first' => false, 'opens' => 1, 'keepCache' => false, 'stale' => null];
	array_map('unlink', glob($options['keepCache'] ? "$dir/{tmp,installed,log}/*" : "$dir/{cache,tmp,installed,log}/*", GLOB_BRACE));
	$url = $options['url'];
	$name = basename($url);
	$GLOBALS['attributeCache'] = [];
	$GLOBALS['downloads'] = [];
	$GLOBALS['saves'] = [];
	$GLOBALS['templates'] = [
		['Name' => 'Fork', 'PluginURL' => "https://example.com/fork/$name", 'pluginVersion' => '9999'],
		['Name' => 'A', 'PluginURL' => $url, 'pluginVersion' => $feed],
	];
	if ($options['first']) $GLOBALS['templates'] = array_reverse($GLOBALS['templates']);
	if ($installed !== null) file_put_contents("$dir/installed/$name", plg($installed, 'installed', $options['installedUrl']));
	if ($tmp !== null) file_put_contents("$dir/tmp/$name", $tmp === 'broken' ? '<PLUGIN' : plg($tmp, 'tmp'));
	if ($online !== null) file_put_contents("$dir/log/online", ['broken' => '<PLUGIN><CHANGES>online</CHANGES>', 'page' => '<html><body>Sign in</body></html>'][$online] ?? plg($online, 'online'));
	if ($options['stale'] !== null) $GLOBALS['attributeCache']["$dir/tmp/$name"] = plg($options['stale'], 'stale');
	$_POST = ['url' => $url.$options['time'], 'repoName' => 'Ann', 'appName' => 'A', 'kind' => $options['kind']];
	for ($i = 0; $i < $options['opens']; $i++) caFetchSidebarSource();
	$result = $GLOBALS['returned'];
	$shown = $result['ok'] ? trim(preg_replace('~^.*<CHANGES>(.*)</CHANGES>.*$~s', '$1', $result['content']).' '.($result['version'] ?? 'without version')) : 'nothing';
	$saved = @simplexml_load_file("$dir/tmp/$name");
	return [$shown, count($GLOBALS['downloads']), $saved ? (string)$saved['version'] : ''];
}

// Not installed
eq('not installed: downloaded text and version', ['online 23', 1, ''], sidebar('22', null, null, '23'));
eq('not installed: second open uses the cache', ['online 23', 1, ''], sidebar('22', null, null, '23', ['opens' => 2]));
eq('not installed: download failed', ['nothing', 1, ''], sidebar('22', null, null, null));
eq('not installed: /tmp/plugins is not used', ['online 23', 1, '24'], sidebar('22', null, '24', '23'));
eq('not installed: not valid XML', ['online', 1, ''], sidebar('22', null, null, 'broken'));
eq('installed from another URL', ['online 23', 1, '24'], sidebar('22', '22', '24', '23', ['installedUrl' => 'https://example.com/a.plg']));
// Installed, and nothing to download
eq('update is later than the feed', ['tmp 23', 0, '23'], sidebar('22', '22', '23', '24'));
eq('update is the version in the feed', ['tmp 22', 0, '22'], sidebar('22', '21', '22', '24'));
eq('everything on the same version', ['installed', 0, '22'], sidebar('22', '22', '22', '24'));
eq('feed is the installed version, nothing in /tmp/plugins', ['installed', 0, ''], sidebar('22', '22', null, '24'));
eq('feed is the installed version, old file in /tmp/plugins', ['installed', 0, '21'], sidebar('22', '22', '21', '24'));
eq('installed is later than the feed', ['installed', 0, ''], sidebar('22', '23', null, '24'));
eq('installed is later than both', ['installed', 0, '23'], sidebar('22', '24', '23', '25'));
eq('broken file in /tmp/plugins', ['installed', 0, ''], sidebar('22', '22', 'broken', '24'));
eq('versions compare as the plugin manager does', ['tmp 1.10', 0, '1.10'], sidebar('1.1', '1.1', '1.10', null));
eq('update with a letter', ['tmp 2026.12.21a', 0, '2026.12.21a'], sidebar('2026.12.21', '2026.12.21', '2026.12.21a', null));
eq('first app in the feed', ['tmp 23', 0, '23'], sidebar('22', '22', '23', null, ['first' => true]));
eq('feed without a time', ['tmp 23', 0, '23'], sidebar('22', '22', '23', null, ['time' => '']));
eq('URL with a query of its own', ['tmp 23', 0, '23'], sidebar('22', '22', '23', null, ['url' => PLUGIN_URL.'?ref=main']));
// Installed, and the feed is later than both
eq('download is saved in /tmp/plugins', ['online 22', 1, '22'], sidebar('22', '21', '21', '22'));
eq('and saved in one step', ["$dir/tmp/a.plg"], $GLOBALS['saves']);
eq('and the update is not hidden by old attributes', [], $GLOBALS['attributeCache']);
eq('download is later than the feed', ['online 23', 1, '23'], sidebar('22', '21', null, '23'));
eq('second open downloads nothing', ['online 22', 1, '22'], sidebar('22', '21', null, '22', ['opens' => 2]));
eq('download is behind the feed, but an update', ['online 22', 1, '22'], sidebar('23', '21', null, '22', ['opens' => 3]));
eq('download is still the installed version', ['installed', 1, ''], sidebar('22', '21', null, '21', ['opens' => 3]));
eq('download does not replace a later update', ['tmp 22', 1, '22'], sidebar('23', '20', '22', '21'));
eq('download failed: update stays and is shown', ['tmp 22', 1, '22'], sidebar('23', '21', '22', null));
eq('download failed: no update to show', ['nothing', 1, '21'], sidebar('22', '21', '21', null));
eq('download is not valid XML: tried again', ['nothing', 2, ''], sidebar('22', '21', null, 'broken', ['opens' => 2]));
eq('download is a page: tried again', ['nothing', 2, ''], sidebar('22', '21', null, 'page', ['opens' => 2]));
$saveFails = true;
eq('saving failed: no update to show', ['nothing', 1, ''], sidebar('22', '21', null, '22'));
eq('saving failed: update stays and is shown', ['tmp 22', 1, '22'], sidebar('23', '21', '22', '23'));
$saveFails = false;
eq('version is that of the text, not of an old cache', ['tmp 24', 0, '24'], sidebar('22', '21', '24', null, ['stale' => '22']));
eq('download compares as the plugin manager does', ['online 1.1a', 1, '1.1a'], sidebar('1.2', '1.10', null, '1.1a'));
$foundMeanwhile = '24';
eq('Unraid finds a later update during the download', ['found 24', 1, '24'], sidebar('23', '21', null, '23'));
eq('another request replaces the update during the download', ['found 24', 1, '24'], sidebar('23', '20', '21', '23'));
$foundMeanwhile = '';
sidebar('23', '21', null, '23');
eq('another branch does not use that download', ['online 22', 1, '22'], sidebar('22', '21', null, '22', ['url' => str_replace('/main/', '/dev/', PLUGIN_URL), 'keepCache' => true]));
eq('space after the installed URL', ['online 22', 1, '22'], sidebar('22', '21', null, '22', ['installedUrl' => PLUGIN_URL.' ']));
eq('and is not in the download', [PLUGIN_URL.'?v=123'], $GLOBALS['downloads']);
$ca = 'https://raw.githubusercontent.com/unraid/community.applications/';
$preview = $ca.'pr-previews/pr/5/community.applications.plg';
eq('CA preview is an install of CA', ['online 21', 1, '21'], sidebar('22', '20', null, '21', ['url' => $ca.'master/plugins/community.applications.plg', 'installedUrl' => $preview]));
eq('and is downloaded from its own URL', [$preview.'?v=123'], $GLOBALS['downloads']);
// Others
eq('ReadMe', ['online without version', 1, '23'], sidebar('22', '22', '23', '24', ['kind' => 'readme']));
$GLOBALS['templates'] = [];
$_POST['kind'] = 'changes';
$_POST['url'] = 'https://example.com/container.xml';
caFetchSidebarSource();
eq('container template has no version', false, isset($GLOBALS['returned']['version']));
suite_done();
