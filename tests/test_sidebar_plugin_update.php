<?php
/* The sidebar offers a plugin update only when the feed or the staged copy is
   newer than the installed version. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
caTestLoadFunctions('skins/Narrow/skin_helpers.php', ['caPluginCanUninstall']);
$staging = sys_get_temp_dir().'/ca-plugin-update-'.getmypid();
mkdir($staging);
define('CA_PATHS', ['pluginTempDownload'=>"$staging/missing", 'pluginPending'=>"$staging/pending/"]);
$GLOBALS['caSettings'] = ['NoInstalls'=>false];
function checkInstalledPlugin($template) { return true; }
function ca_plugin($attribute, $file) {
	if ($attribute !== 'version') return false;
	return strpos($file, '/var/log/plugins/') === 0 ? $GLOBALS['installed'] : $GLOBALS['staged'];
}
$source = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin_helpers.php');
if (!preg_match('/^function caBuildActionsContext\(.*?^\t?\}$/ms', $source, $match)) {
	throw new RuntimeException('Missing production function: caBuildActionsContext');
}
$skin = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin.php');
if (!preg_match('/^\tif \(\$Plugin && isset\(\$installedVersion\)\) \{.*?^\t\}$/ms', $skin, $versionRows)) {
	throw new RuntimeException('Missing version rows in displayPopup');
}
if (!preg_match('/^\tif \(\$Plugin && ! isset\(\$installedVersion\)\) \{.*?^\t\}$/ms', $skin, $currentRow)) {
	throw new RuntimeException('Missing current version row in displayPopup');
}
eval(str_replace('/tmp/plugins/', "$staging/", $match[0]));
$helpers = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/helpers.php');
if (!preg_match('/^function caSetPluginUpdate\(.*?^\}$/ms', $helpers, $match)) {
	throw new RuntimeException('Missing production function: caSetPluginUpdate');
}
eval(str_replace('/tmp/plugins/', "$staging/", $match[0]));

/* The version the details table offers as an upgrade, or null without that row. */
function upgradeRow(array $template): ?string {
	global $versionRows;
	$detailsRows = [];
	extract($template);
	eval($versionRows[0]);
	return preg_match('~Upgrade Version</td><td[^>]*>([^<]*)<~', implode('', $detailsRows), $row) ? $row[1] : null;
}
function sidebarUpdate(string $installed, string $feed, ?string $staged): array {
	global $staging;
	$GLOBALS['installed'] = $installed;
	$GLOBALS['staged'] = $staged;
	if ($staged !== null) touch("$staging/example.plg");
	$template = ['Plugin'=>true, 'Language'=>false, 'NoInstall'=>false, 'Name'=>'Example', 'pluginVersion'=>$feed];
	$actions = caBuildActionsContext($template, [], [], null, null, 'example.plg');
	@unlink("$staging/example.plg");
	return [$template['UpdateAvailable'], in_array('Update', array_column($actions, 'text'), true), upgradeRow($template)];
}
try {
	eq('feed behind the installed version', [false, false, null], sidebarUpdate('2026.12.21', '2026.12.20', null));
	eq('feed behind, staged copy same as installed', [false, false, null], sidebarUpdate('2026.12.21', '2026.12.20', '2026.12.21'));
	eq('everything on the same version', [false, false, null], sidebarUpdate('2026.12.21', '2026.12.21', '2026.12.21'));
	eq('feed and staged copy both older', [false, false, null], sidebarUpdate('2026.12.21', '2026.12.20', '2026.12.19'));
	eq('feed newer', [true, true, '2026.12.22'], sidebarUpdate('2026.12.21', '2026.12.22', null));
	eq('staged copy newer than a stale feed', [true, true, '2026.12.21a'], sidebarUpdate('2026.12.21', '2026.12.20', '2026.12.21a'));
	eq('markup in a staged version is escaped', [true, true, '2026.12.22&lt;b&gt;'], sidebarUpdate('2026.12.21', '2026.12.20', '2026.12.22<b>'));
	$installedVersion = '2026.12.21<b>';
	[$Plugin, $UpdateAvailable, $pluginVersion, $detailsRows] = [true, false, '2026.12.21', []];
	eval($versionRows[0]);
	ok('markup in the installed version is escaped', strpos(implode('', $detailsRows), '2026.12.21&lt;b&gt;<') !== false);
	unset($installedVersion);
	[$pluginVersion, $detailsRows] = ['2026.12.21<b>', []];
	eval($currentRow[0]);
	ok('markup in the current version is escaped', strpos(implode('', $detailsRows), '2026.12.21&lt;b&gt;<') !== false);
} finally {
	@unlink("$staging/example.plg");
	rmdir($staging);
}
suite_done();
