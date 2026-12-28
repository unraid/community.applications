<?php
/* The change log of an installed plugin comes from /tmp/plugins when that copy is later
   than the feed. Everything else is downloaded and cached. */
require_once __DIR__.'/lib.php';
$root = dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include';
require_once "$root/plugin_identity.php";
$dir = sys_get_temp_dir().'/ca-changelog-'.bin2hex(random_bytes(6));
foreach (['', '/cache', '/tmp', '/installed'] as $folder) mkdir($dir.$folder);
register_shutdown_function(static function () use ($dir) {
	array_map('unlink', glob("$dir/*/*"));
	array_map('rmdir', glob("$dir/*"));
	rmdir($dir);
});
define('CA_PATHS', ['templates-community' => "$dir/cache"]);
function caIsPublicHttpUrl($url) { return true; }
function getPost($name, $default) { return $_POST[$name] ?? $default; }
function postReturn($value) { $GLOBALS['returned'] = $value; }
function ca_plugin($attribute, $file) {
	$xml = @simplexml_load_file($file);
	return $xml && isset($xml[$attribute]) ? (string)$xml[$attribute] : false;
}
function download_url($url, $path) {
	file_put_contents($path, $GLOBALS['online']);
	return $GLOBALS['online'];
}
foreach (['helpers.php' => ['alphaNumeric', 'searchArray', 'checkInstalledPlugin', 'caFetchCachedSource', 'caLaterPluginSource'], 'exec.php' => ['caFetchSidebarSource']] as $file => $names) {
	foreach ($names as $name) {
		if (!preg_match('/^function '.$name.'\(.*?^\}/ms', file_get_contents("$root/$file"), $match)) {
			// Lets the checks run, and fail, on code from before this function.
			if ($name === 'caLaterPluginSource') continue;
			throw new RuntimeException("Missing production function: $name");
		}
		eval(str_replace(['/tmp/plugins/', '/var/log/plugins/'], ["$dir/tmp/", "$dir/installed/"], $match[0]));
	}
}

const PLUGIN_URL = 'https://raw.githubusercontent.com/ann/plug/main/a.plg';
function plg(string $version, string $url = PLUGIN_URL): string {
	return "<?xml version='1.0'?>\n<!DOCTYPE PLUGIN [\n<!ENTITY version \"$version\">\n<!ENTITY url \"$url\">\n]>\n<PLUGIN name=\"a\" version=\"&version;\" pluginURL=\"&url;\"></PLUGIN>\n";
}
/* Where the change log comes from: "tmp", or "download", which also has to be cached. */
function source(string $feed, ?string $tmp, ?string $installed, string $kind = 'changes', string $url = PLUGIN_URL, string $feedTime = '?v=123'): string {
	global $dir;
	array_map('unlink', glob("$dir/*/*"));
	$GLOBALS['templates'] = [
		['Name' => 'Fork', 'PluginURL' => 'https://example.com/fork/'.basename($url), 'pluginVersion' => '9999'],
		['Name' => 'A', 'PluginURL' => $url, 'pluginVersion' => $feed],
	];
	if ($GLOBALS['pluginFirst'] ?? false) $GLOBALS['templates'] = array_reverse($GLOBALS['templates']);
	$GLOBALS['online'] = 'download';
	$name = basename($url);
	if ($tmp !== null) file_put_contents("$dir/tmp/$name", $tmp);
	if ($installed !== null) file_put_contents("$dir/installed/$name", $installed);
	$_POST = ['url' => $url.$feedTime, 'repoName' => 'Ann', 'appName' => 'A', 'kind' => $kind];
	caFetchSidebarSource();
	$content = $GLOBALS['returned']['content'];
	$cached = count(glob("$dir/cache/*"));
	if ($content === 'download') return $cached === 1 ? 'download' : 'download, not cached';
	return $content === $tmp ? ($cached === 0 ? 'tmp' : 'tmp, also downloaded') : 'something else';
}

$old = plg('2026.12.21');
$new = plg('2026.12.22');
eq('update that the feed does not have yet', 'tmp', source('2026.12.21', $new, $old));
eq('that update was installed', 'tmp', source('2026.12.21', $new, $new));
eq('update with a letter', 'tmp', source('2026.12.21', plg('2026.12.21a'), $old));
eq('versions compare as the plugin manager does', 'tmp', source('1.1', plg('1.10'), plg('1.1')));
eq('same version as the feed', 'download', source('2026.12.22', $new, $old));
eq('feed is later', 'download', source('2026.12.23', $new, $old));
eq('nothing in /tmp/plugins', 'download', source('2026.12.21', null, $old));
eq('not installed', 'download', source('2026.12.21', $new, null));
eq('installed from another URL', 'download', source('2026.12.21', $new, plg('2026.12.21', 'https://example.com/a.plg')));
eq('update moves to another URL', 'tmp', source('2026.12.21', plg('2026.12.22', 'https://example.com/a.plg'), $old));
eq('broken file in /tmp/plugins', 'download', source('2026.12.21', '<PLUGIN', $old));
eq('ReadMe', 'download', source('2026.12.21', $new, $old, 'readme'));
$canonical = 'https://raw.githubusercontent.com/unraid/community.applications/master/plugins/community.applications.plg';
$preview = plg('2026.12.22', 'https://raw.githubusercontent.com/unraid/community.applications/pr-previews/pr/5/community.applications.plg');
eq('CA preview counts as CA', 'tmp', source('2026.12.21', $preview, $preview, 'changes', $canonical));
eq('feed without a time', 'tmp', source('2026.12.21', $new, $old, 'changes', PLUGIN_URL, ''));
$query = PLUGIN_URL.'?ref=main';
eq('URL with a query of its own', 'tmp', source('2026.12.21', plg('2026.12.22', $query), plg('2026.12.21', $query), 'changes', $query));
$GLOBALS['pluginFirst'] = true;
eq('first app in the feed', 'tmp', source('2026.12.21', $new, $old));
// An app that is not in the feed, such as a container's template
$GLOBALS['templates'] = [];
eq('app without a plugin in the feed', '', function_exists('caLaterPluginSource') ? caLaterPluginSource('https://example.com/a.xml') : '');
suite_done();
