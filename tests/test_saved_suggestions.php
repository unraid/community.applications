<?php
/* The search suggestions are made once per feed, without loading the templates after that. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
$dir = sys_get_temp_dir().'/ca-suggestions-'.getmypid();
mkdir($dir);
define('CA_PATHS', ['community-templates-info'=>"$dir/templates", 'autoComplete'=>"$dir/list", 'categoryList'=>"$dir/categories"]);
function readJsonFile($file, $default = []) { return is_file($file) ? unserialize(file_get_contents($file)) : $default; }
function writeJsonFile($file, &$value) { return file_put_contents($file, serialize($value)); }
function tr($text) { return $GLOBALS['words'][$text] ?? $text; }
function getSettings() { $GLOBALS['caSettings'] = ($GLOBALS['settingsFile'] ?? []) + $GLOBALS['caSettings']; }
function postReturn($result) { $GLOBALS['response'] = $result['autocomplete']; }
caTestLoadFunctions('include/helpers.php', ['addMissingVars', 'startsWith', 'caTemplatesVersion', 'getGlobals']);
/* The function requires its helpers by folder, and here that folder is tests/. */
$helpers = dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include';
preg_match('/^function populateAutoComplete\(.*?^\}/ms', file_get_contents("$helpers/exec.php"), $source);
eval(str_replace('__DIR__', var_export($helpers, true), $source[0]));

/** Save a feed the way a download does: a new file moved over the old one. */
function feed(array $templates): void {
	file_put_contents(CA_PATHS['community-templates-info'].'.new', serialize($templates));
	rename(CA_PATHS['community-templates-info'].'.new', CA_PATHS['community-templates-info']);
}
/** One request: what it returned, and whether it had to load the templates. */
function visit(): array {
	unset($GLOBALS['templates'], $GLOBALS['templatesVersion']);
	populateAutoComplete();
	return [$GLOBALS['response'], isset($GLOBALS['templates'])];
}

$words = [];
$caSettings = ['hideDeprecated'=>'true', 'hideIncompatible'=>'true'];
file_put_contents(CA_PATHS['categoryList'], serialize([['Cat'=>'Tools:']]));
$app = fn($name, $more = []) => $more + ['SortName'=>$name, 'Compatible'=>true];
try {
	eq('no feed yet: only the categories are suggested', [['Tools', 'Language'], true], visit());
	ok('no feed yet: nothing is saved', !is_file(CA_PATHS['autoComplete']));
	feed([$app('plex'), $app('oldie', ['Deprecated'=>true])]);
	eq('the first visit makes the list', [['Tools', 'plex', 'Language'], true], visit());
	eq('the next visit returns the same list without loading the templates', [['Tools', 'plex', 'Language'], false], visit());
	$caSettings['hideDeprecated'] = 'false';
	eq('a changed hide setting makes the list again', [['Tools', 'plex', 'oldie', 'Language'], true], visit());
	$caSettings['hideDeprecated'] = 'true';
	visit();
	feed([$app('plex'), $app('oldie', ['Deprecated'=>true]), $app('alien', ['Compatible'=>false])]);
	foreach (['hideDeprecated', 'hideIncompatible'] as $setting) {
		if ( is_file(CA_PATHS['autoComplete']) ) unlink(CA_PATHS['autoComplete']);
		$settingsFile = [$setting=>'false'];
		visit();
		$settingsFile = [];
		$caSettings[$setting] = 'true';
		eq("$setting changes during a request: it is not mixed into the saved list", [['Tools', 'plex', 'Language'], false], visit());
	}
	feed([$app('plex'), $app('oldie', ['Deprecated'=>true])]);
	visit();
	$words = ['Tools:'=>'Werkzeuge:', 'Language'=>'Sprache'];
	eq('another language makes the list again', [['Werkzeuge', 'plex', 'Sprache'], true], visit());
	eq('that list is saved too', [['Werkzeuge', 'plex', 'Sprache'], false], visit());
	$words = [];
	visit();
	feed([$app('emby')]);
	eq('a new feed makes the list again', [['Tools', 'emby', 'Language'], true], visit());
	unlink(CA_PATHS['community-templates-info']);
	eq('a list is not used once its feed is gone', [['Tools', 'Language'], true], visit());
} finally {
	array_map('unlink', glob("$dir/*"));
	rmdir($dir);
}
suite_done();
