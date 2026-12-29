<?php
/* The cards, the app panel and the Action Centre offer a plugin update in the same cases. */
require_once __DIR__.'/lib.php';
$root = dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/';
$staging = sys_get_temp_dir().'/ca-plugin-check-'.getmypid();
mkdir($staging);
define('CA_PATHS', ['pluginTempDownload'=>"$staging/missing", 'pluginPending'=>"$staging/pending/"]);
$GLOBALS['caSettings'] = ['NoInstalls'=>false];
function checkInstalledPlugin($template) { return true; }
function ca_plugin($attribute, $file, $dontCache = false) {
	if ($attribute === 'pluginURL') return 'https://example.com/'.basename($file);
	if ($attribute !== 'version') return false;
	return strpos($file, '/var/log/plugins/') === 0 ? $GLOBALS['installed'] : file_get_contents($file);
}
$load = function(string $file, string $name, string $indent = '') use ($root, $staging) {
	if (!preg_match('/^'.$indent.'(?:private static )?function '.$name.'\(.*?^'.$indent.'\}$/ms', file_get_contents($root.$file), $match)) {
		throw new RuntimeException("Missing production function: $name");
	}
	return str_replace('/tmp/plugins/', "$staging/", $match[0]);
};
eval($load('include/helpers.php', 'caSetPluginUpdate'));
eval($load('skins/Narrow/skin_helpers.php', 'caPluginCanUninstall'));
eval($load('skins/Narrow/skin_helpers.php', 'caBuildActionsContext'));
eval($load('skins/Narrow/skin_helpers.php', 'caProcessPluginTemplate'));
eval('class ActionCentre {'.$load('include/previous_apps_helpers.php', 'collectInstalledPluginApplications', "\t").'
	private static function collectInstalledLanguagePacks() { return []; }
	static function plugins($templates, &$count) { return self::collectInstalledPluginApplications($templates, true, $count); }
}');

/* What each place offers: [panel, card, Action Centre]. */
function offers(string $installed, ?string $feed, ?string $staged, array $extra = []): array {
	global $staging;
	$GLOBALS['installed'] = $installed;
	$filename = basename($extra['PluginURL'] ?? 'example.plg');
	if ($staged !== null) file_put_contents("$staging/$filename", $staged);
	$template = $extra + ['Plugin'=>true, 'PluginURL'=>'https://example.com/example.plg', 'Language'=>false, 'NoInstall'=>false,
		'Name'=>'Example', 'Compatible'=>true, 'pluginVersion'=>$feed, 'UpdateAvailable'=>false];
	if ($feed === null) unset($template['pluginVersion']);
	$panelTemplate = $template;
	$panel = caBuildActionsContext($panelTemplate, [], [], null, null, $filename);
	[$cardTemplate, $card] = caProcessPluginTemplate($template);
	$count = 0;
	$centre = ActionCentre::plugins([$template], $count);
	@unlink("$staging/$filename");
	$hasUpdate = fn($actions) => in_array('Update', array_column($actions, 'text'), true);
	eq('card flag matches its menu', $hasUpdate($card), $cardTemplate['UpdateAvailable']);
	eq('panel flag matches its menu', $hasUpdate($panel), $panelTemplate['UpdateAvailable']);
	eq('Action Centre count matches its list', count($centre), $count);
	return [$hasUpdate($panel), $hasUpdate($card), $count === 1];
}

try {
	eq('newer feed', [true, true, true], offers('2026.12.21', '2026.12.22', null));
	eq('newer staged copy', [true, true, true], offers('2026.12.21', '2026.12.20', '2026.12.21a'));
	eq('same version', [false, false, false], offers('2026.12.21', '2026.12.21', '2026.12.21'));
	eq('older feed and staged copy', [false, false, false], offers('2026.12.21', '2026.12.20', '2026.12.19'));
	eq('CA is offered in its panel only', [true, false, false], offers('2026.12.21', '2026.12.22', null,
		['Name'=>'Community Applications', 'PluginURL'=>'https://example.com/community.applications.plg']));
	set_error_handler(function($type, $message) {
		if (error_reporting() & $type) eq('no PHP warning without a feed version', '', $message);
		return true;
	});
	eq('no feed version, newer staged copy', [true, true, true], offers('2026.12.21', null, '2026.12.22'));
	eq('no feed version, same staged copy', [false, false, false], offers('2026.12.21', null, '2026.12.21'));
	eq('no feed version, no staged copy', [false, false, false], offers('2026.12.21', null, null));
	restore_error_handler();
	eq('uninstall-only plugins still get updates', [true, true, true], offers('2026.12.21', '2026.12.22', null, ['UninstallOnly'=>true]));
	eq('outdated saved flag', [false, false, false], offers('2026.12.21', '2026.12.21', null, ['UpdateAvailable'=>true]));
} finally {
	@unlink("$staging/example.plg");
	rmdir($staging);
}
suite_done();
