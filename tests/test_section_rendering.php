<?php
/* The code that shows the saved list: the pin on a card, the scroll labels of each section, the Pinned Apps page,
   and a plugin update check that saves the list again. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
$plugin = dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications';
$folder = sys_get_temp_dir().'/ca-rendering-'.bin2hex(random_bytes(4));
mkdir($folder);
register_shutdown_function(function() use ($folder) {
	array_map('unlink', glob("$folder/*"));
	rmdir($folder);
});
$keys = ['pinnedV2','community-templates-displayed','community-templates-catSearchResults','repositoriesDisplayed','repositoryList'];
define('CA_PATHS', array_combine($keys, array_map(fn($key) => "$folder/$key", $keys)));
set_error_handler(function($level, $message) { if (error_reporting() & $level) $GLOBALS['warnings'][] = $message; return true; });
$warnings = [];

function readJsonFile($file, $default = []) { return is_file($file) ? json_decode(file_get_contents($file), true) : $default; }
function writeJsonFile($file, $value) { file_put_contents($file, json_encode($value)); }
function postReturn($value) { $GLOBALS['response'] = $value; }
function getPost($name, $default) { return $_POST[$name] ?? $default; }
function tr($text) { return $text; }
function debug($message) {}
function startsWith($text, $starts) { foreach ((array)$starts as $start) if (strpos($text, $start) === 0) return true; return false; }
function addMissingVars($template) { return $template + array_fill_keys(['RepositoryTemplate','Language','Plugin','NoInstall','Uninstall'], false); }
function caDockerContext() { return ['info'=>[], 'dockerUpdateStatus'=>[]]; }
function caNormalizeSelectedApps($value) { return [[], []]; }
function caSliceDisplayedTemplates($file, $page) { return $file; }
function caCheckedState() { return ''; }
function caDockerInstalledName() { return ''; }
function caTemplateContainerRunning() { return null; }
function displayCard($template) { return $template['Repository'].($template['Pinned'] ? ' pinned' : ''); }
function checkPluginUpdate($file) { return true; }
caTestLoadFunctions('include/helpers.php', ['mySort','caHtml','caPinKey','caPinnedApps']);
caTestLoadFunctions('skins/Narrow/skin_helpers.php', ['caResolvePinnedState','caRenderPinnedSpan']);
caTestLoadFunctions('skins/Narrow/skin.php', ['my_display_apps','display_apps','caBuildAlphaBar','caBuildAlphaBarAlpha','caBuildAlphaBarDate']);
caTestLoadFunctions('include/exec.php', ['updatePLGstatus']);
preg_match('/^function pinnedApps\(.*?^\}/ms', file_get_contents("$plugin/include/exec.php"), $source);
eval(str_replace('__DIR__', var_export("$plugin/include", true), $source[0]));

$caSettings = ['favourite'=>'', 'NoInstalls'=>true, 'maxPerPage'=>1, 'unRaidVersion'=>'7.2.0'];
$sortOrder = ['sortBy'=>'Name', 'sortDir'=>'Up'];
function app(string $name, string $repository): array { return ['Name'=>$name, 'SortName'=>$name, 'Repository'=>$repository, 'RepoName'=>'Other', 'Compatible'=>true]; }
function cards(array $apps): array { $GLOBALS['caSettings']['maxPerPage'] = 24; return my_display_apps($apps, 1, false, false, true, false)['cards']; }

writeJsonFile(CA_PATHS['pinnedV2'], ['me/app:latest&App'=>'me/app:latest&App', 'library/web&Web'=>'library/web&Web']);
eq('a card shows its pin in every form of its image name', ['me/app pinned','me/app:latest pinned','me/app:beta','web pinned','_/web pinned','other/web'],
	cards([app('App','me/app'), app('App','me/app:latest'), app('App','me/app:beta'), app('Web','web'), app('Web','_/web'), app('Web','other/web')]));

/* The popup has its Pin button in two places. Each needs the same data-pindata as the card */
preg_match_all("~<div class='caButton supportPopup pinPopup .*</div>~", file_get_contents("$plugin/skins/Narrow/skin.php"), $buttons);
eq('the popup has two places for the Pin button', 2, count($buttons[0]));
preg_match("~data-pindata='[^']*'~", caRenderPinnedSpan(app("O'App", 'me/app:latest')), $marker);
foreach ($buttons[0] as $number => $button) {
	$template = app("O'App", 'me/app');
	caResolvePinnedState($template, caPinnedApps());
	extract($template);
	ob_start();
	eval("?>$button");
	$html = ob_get_clean();
	ok("Pin button $number has the value of the marker on the card", str_contains($html, $marker[0]));
	ok("Pin button $number sends the image name as the app has it", str_contains($html, "data-repository='me/app'"));
}

$templates = [app('App','me/app'), app('Web','web'), app('Zed','me/zed')];
writeJsonFile(CA_PATHS['pinnedV2'], ['me/app:latest&App'=>'me/app:latest&App', 'me/app&App'=>'me/app&App', 'library/web&Web'=>'library/web&Web']);
pinnedApps();
eq('the Pinned Apps page has an app once when it is saved in two forms', ['App','Web'], array_column(readJsonFile(CA_PATHS['community-templates-displayed'])['community'], 'Name'));

$list = ['community'=>array_map(fn($name) => app($name, 'me/x') + ['PluginURL'=>"https://x/$name.plg"], ['m','z','a','b','c','d']),
	'searchSections'=>[['name'=>'officialHit','size'=>2], ['name'=>'nameHit','size'=>4]]];
writeJsonFile(CA_PATHS['community-templates-displayed'], $list);
function getPageNavigation() { return ''; }
$caSettings['maxPerPage'] = 1;
eq('the scroll labels follow the saved sections', ['m','z','a','b','c','d'], array_column(display_apps(1, false, false, true)['alphaBar'], 'l'));

$_POST = ['filename'=>'b.plg'];
updatePLGstatus();
$saved = readJsonFile(CA_PATHS['community-templates-displayed']);
eq('a plugin update check keeps the sections', $list['searchSections'], $saved['searchSections']);
eq('and marks only that plugin', ['b'], array_column(array_filter($saved['community'], fn($app) => ! empty($app['UpdateAvailable'])), 'Name'));
eq('no PHP warnings', [], $warnings);
suite_done();
