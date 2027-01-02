<?php
/* The stored templates only hold what CA uses, and the dates of repositories count every app. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
error_reporting(E_ALL);
$warnings = [];
set_error_handler(function($severity, $message) use (&$warnings) { if (error_reporting() & $severity) $warnings[] = $message; return true; });

$dir = sys_get_temp_dir().'/ca-fields-'.bin2hex(random_bytes(6));
mkdir($dir);
$paths = ['templates-community'=>$dir];
foreach (['currentServer','lastUpdated-old','ignoredRepos','invalidXML_txt','categoryList','repositoryList','extraBlacklist','extraDeprecated'] as $key) $paths[$key] = "$dir/$key";
define('CA_PATHS', $paths);
$written = [];
function ca_file_put_contents($path, $value) {}
function writeJsonFile($path, $value) { $GLOBALS['written'][basename($path)] = $value; }
function readJsonFile($path, $default = []) { return $default; }
function updatePluginSupport($templates) {}
function pluginDupe() {}
caTestLoadFunctions('include/exec.php', ['processApplicationFeed']);
caTestLoadFunctions('include/helpers.php', ['alphaNumeric', 'getAuthor', 'caNetworkWarning', 'caRemoveNetworkWarning', 'computePluginTrendsFromStats', 'fixTemplates', 'versionCheck', 'moderateTemplates']);
$GLOBALS['caSettings'] = ['unRaidVersion'=>'7.2.0'];

function app($name, $more = []) {
	return $more + ['Name'=>$name, 'Repo'=>"$name repo", 'Repository'=>"me/$name", 'FirstSeen'=>1600000000];
}
function runFeed($apps) {
	processApplicationFeed(['last_updated_timestamp'=>1, 'applist'=>$apps, 'categories'=>[], 'repositories'=>[], 'blacklisted'=>[], 'deprecated'=>[]], 'test');
	moderateTemplates();
	return array_column($GLOBALS['templates'], null, 'Name');
}

$apps = runFeed([
	app('plain', ['Date'=>'2026-09-24', 'downloads'=>5, 'trends'=>[1,2,3], 'topTrending'=>2]),
	app('plugin', ['Plugin'=>true, 'PluginURL'=>'https://x/plugin.plg', 'pluginStats'=>['T'=>9], 'downloads'=>9]),
	app('commented', ['ModeratorComment'=>'Use another app']),
	app('minimum', ['MinVer'=>'6.12.0']),
	app('newer', ['MinVer'=>'7.3.0']),
	app('update', ['MinVer'=>'6.12.0', 'UpdateMinVer'=>'6.7.0-rc1']),
	app('updateHigher', ['MinVer'=>'6.9.0', 'UpdateMinVer'=>'6.12.0']),
	app('updateOnly', ['UpdateMinVer'=>'6.12.0']),
]);
foreach (['plain','plugin'] as $name) {
	foreach (['Date','BrandNewApp','totalDownloads','trendDelta','trendAverage','ModeratorComment','MinVer'] as $field) {
		ok("$name app: $field is not stored", ! array_key_exists($field, $apps[$name]));
	}
}
eq('the downloads and the trend of the feed stay', [5, 2], [$apps['plain']['downloads'], $apps['plain']['topTrending']]);
eq('a moderator comment stays', 'Use another app', $apps['commented']['ModeratorComment']);
eq('an app without MinVer is compatible', true, $apps['plain']['Compatible']);
eq('an app for a newer Unraid is not compatible', false, $apps['newer']['Compatible']);
eq('MinVer stays', '6.12.0', $apps['minimum']['MinVer']);
eq('the higher of MinVer and UpdateMinVer counts, compared as versions', ['6.12.0','6.12.0','6.12.0'], [$apps['update']['MinVer'], $apps['updateHigher']['MinVer'], $apps['updateOnly']['MinVer']]);

runFeed([
	app('new', ['Repo'=>'A', 'FirstSeen'=>1700000000]),
	app('old', ['Repo'=>'A', 'FirstSeen'=>1500000000, 'ModeratorComment'=>'No longer maintained']),
	app('only', ['Repo'=>'B', 'FirstSeen'=>1550000000, 'ModeratorComment'=>'No longer maintained']),
	app('real', ['Repo'=>'C', 'FirstSeen'=>1650000000]),
	app('copy', ['Repo'=>'C', 'FirstSeen'=>1400000000, 'ModeratorComment'=>'Duplicated Template']),
	app('dated', ['Repo'=>'D', 'FirstSeen'=>1650000000]),
	app('before', ['Repo'=>'D', 'FirstSeen'=>1, 'ModeratorComment'=>'No longer maintained']),
]);
$first = array_map(fn($repo) => $repo['FirstSeen'] ?? null, $written['repositoryList']);
eq('an app with a moderator comment counts for the date of its repository', 1500000000, $first['A']);
eq('a repository with only such an app has a date', 1550000000, $first['B']);
eq('a duplicated template does not count', 1650000000, $first['C']);
eq('an app without a known date (1) leaves its repository without a known date', 1, $first['D']);

/* The sort buttons, the code that renames them and the sort itself must use the same names. */
$root = dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/';
preg_match_all("/class='sortIcons[^>]*data-sortBy='(\w+)'/", file_get_contents($root.'skins/Narrow/skin.html'), $buttons);
foreach (['downloads'=>'el_dl_total', 'previousMonthDownloads'=>'el_dl_last'] as $field => $variable) {
	ok("a sort button uses $field", in_array($field, $buttons[1], true));
	ok("the page renames the $field button for repositories", str_contains(file_get_contents($root.'Apps.page'), "$variable = $.find(\".sortIcons[data-sortby='$field']\")"));
	ok("the $field button has the number icon", (bool)preg_match('/if \([^\n]*by === "'.strtolower($field).'"[^\n]*\)\s*return [^\n]*ca_sortInd_numDesc/', file_get_contents($root.'javascript/helpers.js')));
}
caTestLoadFunctions('include/helpers.php', ['mySort']);
$sortOrder = ['sortBy'=>'downloads', 'sortDir'=>'Down'];
$list = [['ID'=>'none'], ['ID'=>'zero', 'downloads'=>0], ['ID'=>'nine', 'downloads'=>9], ['ID'=>'ten', 'downloads'=>10]];
mySort($list);
eq('Downloads Total sorts by number, and apps without a figure come last', ['ten','nine','zero','none'], array_column($list, 'ID'));
eq('no PHP warnings', [], $warnings);
@rmdir($dir);
suite_done();
