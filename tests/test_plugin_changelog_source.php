<?php
/* The change log of a plugin comes from its newest .plg: the cached download, the
   update that Unraid found, or the installed copy. Nothing is downloaded. */
require_once __DIR__.'/lib.php';
$root = dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include';
require_once "$root/plugin_identity.php";
$dir = sys_get_temp_dir().'/ca-changelog-'.bin2hex(random_bytes(6));
foreach (['', '/cache', '/staged', '/installed'] as $folder) mkdir($dir.$folder);
register_shutdown_function(static function () use ($dir) {
	array_map('unlink', glob("$dir/*/*"));
	array_map('rmdir', glob("$dir/*"));
	rmdir($dir);
});
define('CA_PATHS', ['templates-community' => "$dir/cache"]);
function caIsPublicHttpUrl($url) { return true; }
function getPost($name, $default) { return $_POST[$name] ?? $default; }
function postReturn($value) { $GLOBALS['returned'] = $value; }
function download_url($url, $path) {
	$GLOBALS['downloads']++;
	if ($GLOBALS['online'] === null) return false;
	file_put_contents($path, $GLOBALS['online']);
	return $GLOBALS['online'];
}
foreach (['helpers.php' => ['alphaNumeric', 'caFetchCachedSource', 'caNewestPluginSource'], 'exec.php' => ['caFetchSidebarSource']] as $file => $names) {
	foreach ($names as $name) {
		if (!preg_match('/^function '.$name.'\(.*?^\}/ms', file_get_contents("$root/$file"), $match)) throw new RuntimeException("Missing production function: $name");
		eval(str_replace(['/tmp/plugins/', '/var/log/plugins/'], ["$dir/staged/", "$dir/installed/"], $match[0]));
	}
}

const PLUGIN_URL = 'https://raw.githubusercontent.com/ann/plug/main/a.plg';
function plg(string $version, string $url = PLUGIN_URL): string {
	return "<?xml version='1.0'?>\n<!DOCTYPE PLUGIN [\n<!ENTITY version \"$version\">\n<!ENTITY url \"$url\">\n]>\n<PLUGIN name=\"a\" version=\"&version;\" pluginURL=\"&url;\"><CHANGES>$version</CHANGES></PLUGIN>\n";
}
/* The version whose changes the sidebar gets, or null when it gets none. */
function shown(?string $cached, ?string $staged, ?string $installed, string $kind = 'changes', string $url = PLUGIN_URL): ?string {
	global $dir;
	array_map('unlink', glob("$dir/*/*"));
	$GLOBALS['online'] = $cached;
	$name = basename($url);
	$GLOBALS['downloads'] = 0;
	$_POST = ['url' => $url.'?v=123', 'repoName' => 'Ann', 'appName' => 'A', 'kind' => $kind];
	if ($cached !== null) caFetchSidebarSource();
	if ($staged !== null) file_put_contents("$dir/staged/$name", $staged);
	if ($installed !== null) file_put_contents("$dir/installed/$name", $installed);
	caFetchSidebarSource();
	return $GLOBALS['returned']['ok'] ? preg_replace('~^.*<CHANGES>(.*)</CHANGES>.*$~s', '$1', $GLOBALS['returned']['content']) : null;
}

eq('update is available', '2026.12.22', shown(plg('2026.12.21'), plg('2026.12.22'), plg('2026.12.21')));
eq('update was installed', '2026.12.22', shown(plg('2026.12.21'), null, plg('2026.12.22')));
eq('update with a letter', '2026.12.21a', shown(plg('2026.12.21'), plg('2026.12.21a'), plg('2026.12.21')));
eq('download is the newest', '2026.12.23', shown(plg('2026.12.23'), plg('2026.12.22'), plg('2026.12.21')));
eq('nothing newer', '2026.12.21', shown(plg('2026.12.21'), plg('2026.12.21'), plg('2026.12.21')));
eq('cached copy is still used', 1, $GLOBALS['downloads']);
eq('not installed', '2026.12.21', shown(plg('2026.12.21'), plg('2026.12.22'), null));
eq('same file name from another URL', '2026.12.21', shown(plg('2026.12.21'), plg('2026.12.23', 'https://example.com/a.plg'), plg('2026.12.22', 'https://example.com/a.plg')));
eq('update moves to another URL', '2026.12.22', shown(plg('2026.12.21'), plg('2026.12.22', 'https://example.com/a.plg'), plg('2026.12.21')));
eq('broken update file', '2026.12.21', shown(plg('2026.12.21'), '<PLUGIN', plg('2026.12.21')));
eq('download failed', '2026.12.22', shown(null, plg('2026.12.22'), plg('2026.12.21')));
eq('download failed, no update waiting', null, shown(null, plg('2026.12.21'), plg('2026.12.21')));
eq('download failed, not installed', null, shown(null, null, null));
eq('ReadMe is not replaced', 'readme', shown('readme', plg('2026.12.22'), plg('2026.12.21'), 'readme'));
eq('container changes are not replaced', '1', shown(plg('1', 'https://example.com/a.xml'), plg('3', 'https://example.com/a.xml'), plg('2', 'https://example.com/a.xml'), 'changes', 'https://example.com/a.xml'));
eq('download that is not valid XML', '2026.12.23 A & B', shown(plg('2026.12.23 A & B'), plg('2026.12.21'), plg('2026.12.21')));
eq('update replaces a download that is not valid XML', '2026.12.22', shown(plg('2026.12.21 A & B'), plg('2026.12.22'), plg('2026.12.20')));
eq('versions compare as the plugin manager does', '1.10', shown(plg('1.1'), plg('1.10'), plg('1.1')));
$canonical = 'https://raw.githubusercontent.com/unraid/community.applications/master/plugins/community.applications.plg';
$preview = plg('2026.12.23', 'https://raw.githubusercontent.com/unraid/community.applications/pr-previews/pr/5/community.applications.plg');
eq('CA preview counts as CA', '2026.12.23', shown(plg('2026.12.21', $canonical), null, $preview, 'changes', $canonical));
suite_done();
