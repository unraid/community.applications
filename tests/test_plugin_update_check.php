<?php
/* The cards, the app panel and the Action Centre offer a plugin update in the same
   cases, and Update never installs a version older than the installed one. */
require_once __DIR__.'/lib.php';
$root = dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/';
$staging = sys_get_temp_dir().'/ca-plugin-check-'.getmypid();
mkdir($staging);
define('CA_PATHS', ['pluginTempDownload'=>"$staging/missing", 'pluginPending'=>"$staging/pending/"]);
$GLOBALS['caSettings'] = ['NoInstalls'=>false];
function checkInstalledPlugin($template) { return true; }
function dropAttributeCache() {}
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
eval($load('include/helpers.php', 'caUpdatePlugin'));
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
	/* my_display_apps skips the plugin card actions while installs are blocked. */
	$blocked = $template['NoInstall'] || $GLOBALS['caSettings']['NoInstalls'];
	[$cardTemplate, $card] = $blocked ? [['UpdateAvailable'=>false], []] : caProcessPluginTemplate($template);
	$count = 0;
	$centre = ActionCentre::plugins([$template], $count);
	@unlink("$staging/$filename");
	$hasUpdate = fn($actions) => in_array('Update', array_column($actions, 'text'), true);
	eq('card flag matches its menu', $hasUpdate($card), $cardTemplate['UpdateAvailable']);
	eq('panel flag matches its menu', $hasUpdate($panel), $panelTemplate['UpdateAvailable']);
	eq('Action Centre count matches its list', count($centre), $count);
	return [$hasUpdate($panel), $hasUpdate($card), $count === 1];
}

/* Runs Update. $download is the version `plugin check` fetches, or null when it fails. */
function update(string $installed, ?string $staged, ?string $download, int $updateExit = 0): array {
	global $staging;
	$GLOBALS['installed'] = $installed;
	if ($staged !== null) file_put_contents("$staging/example.plg", $staged);
	$commands = [];
	$output = '';
	$result = caUpdatePlugin('example.plg', function($command) use (&$commands, $staging, $download, $updateExit) {
		$commands[] = $command;
		if ($command !== "plugin check 'example.plg'") return $updateExit;
		if ($download === null) { @unlink("$staging/example.plg"); return 1; }
		file_put_contents("$staging/example.plg", $download);
		return 0;
	}, function($message) use (&$output) { $output .= $message; });
	@unlink("$staging/example.plg");
	eq('the latest copy is fetched first', "plugin check 'example.plg'", $commands[0]);
	eq('a skipped update says why', count($commands) === 1, $output !== '');
	return [$result, in_array("plugin update 'example.plg'", $commands, true)];
}

try {
	eq('newer feed', [true, true, true], offers('2026.12.21', '2026.12.22', null));
	eq('newer staged copy', [true, true, true], offers('2026.12.21', '2026.12.20', '2026.12.21a'));
	eq('same version', [false, false, false], offers('2026.12.21', '2026.12.21', '2026.12.21'));
	eq('older feed and staged copy', [false, false, false], offers('2026.12.21', '2026.12.20', '2026.12.19'));
	eq('NoInstall with a saved flag', [false, false, false], offers('2026.12.21', '2026.12.22', null, ['NoInstall'=>'reason', 'UpdateAvailable'=>true]));
	$GLOBALS['caSettings']['NoInstalls'] = true;
	eq('installs blocked with a saved flag', [false, false, false], offers('2026.12.21', '2026.12.22', null, ['UpdateAvailable'=>true]));
	$GLOBALS['caSettings']['NoInstalls'] = false;
	$displayApps = file_get_contents($root.'skins/Narrow/skin.php');
	ok('a blocked card clears the saved flag', preg_match('/caProcessPluginTemplate\(\$template\);\s*\} else \{[^}]*\$template\[.UpdateAvailable.\] = false;/', $displayApps) === 1);
	eq('CA itself', [false, false, false], offers('2026.12.21', '2026.12.22', '2026.12.22',
		['Name'=>'Community Applications', 'PluginURL'=>'https://example.com/community.applications.plg', 'UpdateAvailable'=>true]));
	set_error_handler(function($type, $message) {
		if (error_reporting() & $type) eq('no PHP warning without a feed version', '', $message);
		return true;
	});
	eq('no feed version, newer staged copy', [true, true, true], offers('2026.12.21', null, '2026.12.22'));
	eq('no feed version, same staged copy', [false, false, false], offers('2026.12.21', null, '2026.12.21'));
	eq('no feed version, no staged copy', [false, false, false], offers('2026.12.21', null, null));
	restore_error_handler();
	eq('uninstall-only', [false, false, false], offers('2026.12.21', '2026.12.22', '2026.12.22', ['UninstallOnly'=>true]));
	eq('outdated saved flag', [false, false, false], offers('2026.12.21', '2026.12.21', null, ['UpdateAvailable'=>true]));
	eq('uninstall-only with a saved flag', [false, false, false], offers('2026.12.21', '2026.12.22', null, ['UninstallOnly'=>true, 'UpdateAvailable'=>true]));

	eq('a staged copy of the installed version is replaced', [true, true], update('2026.12.21', '2026.12.21', '2026.12.22'));
	eq('an old staged copy is replaced before updating', [true, true], update('2026.12.21', '2026.12.19', '2026.12.22'));
	eq('a missing staged copy is fetched', [true, true], update('2026.12.21', null, '2026.12.21a'));
	eq('an older download is not installed', [true, false], update('2026.12.21', null, '2026.12.19'));
	eq('the same version is not installed', [true, false], update('2026.12.21', null, '2026.12.21'));
	eq('a failed download installs nothing', [false, false], update('2026.12.21', '2026.12.19', null));
	eq('a failed install is reported', [false, true], update('2026.12.21', null, '2026.12.22', 1));
} finally {
	@unlink("$staging/example.plg");
	rmdir($staging);
}
suite_done();
