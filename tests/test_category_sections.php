<?php
/* A category and a search show the official apps, the favourite repositories and the pinned apps together first, then the rest.
   Each section is sorted by itself, also after the sort order changes. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
$plugin = dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications';

$folder = sys_get_temp_dir().'/ca-sections-'.bin2hex(random_bytes(4));
mkdir($folder);
register_shutdown_function(function() use ($folder) {
	array_map('unlink', glob("$folder/*"));
	rmdir($folder);
});
$keys = ['sortOrder','pinnedV2','community-templates-info','community-templates-displayed','community-templates-allSearchResults','community-templates-catSearchResults','repositoriesDisplayed','dockerSearchActive','startupDisplayed'];
define('CA_PATHS', array_combine($keys, array_map(fn($key) => "$folder/$key", $keys)));
touch(CA_PATHS['community-templates-info']);

function readJsonFile($file, $default = []) { return is_file($file) ? json_decode(file_get_contents($file), true) : $default; }
function writeJsonFile($file, $value) { return file_put_contents($file, json_encode($value)); }
function postReturn($value) { $GLOBALS['response'] = $value; }
function getPost($name, $default) { return $_POST[$name] ?? $default; }
function getPostArray($name) { return $_POST[$name]; }
function changeMax($max) {}
function display_apps() { return []; }
function tr($text) { return $text; }
function debug($message) {}
function caFavouriteRepos(): array { return $GLOBALS['favourites'] ?? []; }
caTestLoadFunctions('include/helpers.php', ['mySort','caPinKey','caPinnedApps','startsWith','endsWith','searchText','filterMatch']);
caTestLoadFunctions('skins/Narrow/skin.php', ['caBuildAlphaBar','caBuildAlphaBarAlpha','caBuildAlphaBarDate']);
foreach (['get_content','changeSortOrder','caSortDisplayedRepositories'] as $name) {
	preg_match("/^function $name\(.*?^\}/ms", file_get_contents("$plugin/include/exec.php"), $source);
	eval(str_replace('__DIR__', var_export("$plugin/include", true), $source[0]));
}

$favourites = ["Fav's Repository"];
$caSettings = ['hideDeprecated'=>'false', 'hideIncompatible'=>'false', 'maxPerPage'=>24];
$templates = [];
foreach ([
	['Delta', 'Media:', 'Other', []],
	['Alpha', 'Media:', 'Other', []],
	['Zulu', 'Media:', 'Docker', ['Official'=>true]],
	['Mike', 'Media:', 'Unraid', ['LTOfficial'=>true]],
	['Yankee', 'Media:', "Fav's Repository", []],
	['Bravo', 'Media:', "Fav's Repository", []],
	['Tango', 'Tools:', 'Docker', ['Official'=>true]],
	['Charlie', 'Tools:', 'Other', ['Private'=>true]],
] as [$name, $category, $repository, $extra])
	$templates[] = $extra + ['Name'=>$name, 'SortName'=>$name, 'Category'=>$category, 'RepoName'=>$repository, 'Repo'=>$repository, 'Author'=>'me', 'Repository'=>'me/x',
		'Overview'=>'', 'Blacklist'=>false, 'Deprecated'=>false, 'Compatible'=>true, 'Displayable'=>true, 'Private'=>false, 'Plugin'=>false];

function shown(): array { return array_column(readJsonFile(CA_PATHS['community-templates-displayed'])['community'], 'Name'); }
function browse(array $post): array {
	$GLOBALS['sortOrder'] = ['sortBy'=>'Name', 'sortDir'=>'Up'];
	$_POST = $post;
	get_content();
	return shown();
}
function resort(string $direction): array {
	$_POST = ['sortOrder'=>['sortBy'=>'Name', 'sortDir'=>$direction]];
	changeSortOrder();
	return shown();
}

$up = ['Bravo','Mike','Yankee','Zulu','Alpha','Delta'];
eq('a category shows official apps and the favourite repository together, then the rest', $up, browse(['category'=>'Media:']));
eq('a new sort order changes each section by itself', ['Zulu','Yankee','Mike','Bravo','Delta','Alpha'], resort('Down'));
eq('and so does the next one', $up, resort('Up'));
eq('All Apps is one list', ['Alpha','Bravo','Charlie','Delta','Mike','Tango','Yankee','Zulu'], browse(['category'=>'']));
eq('All Apps stays one list after a new sort order', ['Zulu','Yankee','Tango','Mike','Delta','Charlie','Bravo','Alpha'], resort('Down'));
eq('Show More of a Home row is one list', ['Alpha','Bravo','Delta','Mike','Yankee','Zulu'], browse(['category'=>'Media:', 'homeSection'=>'true']));
eq('and stays one list after a new sort order', ['Zulu','Yankee','Mike','Delta','Bravo','Alpha'], resort('Down'));
eq('private apps are one list', ['Charlie'], browse(['category'=>'PRIVATE']));
ok('without sections', ! isset(readJsonFile(CA_PATHS['community-templates-displayed'])['searchSections']));

/* Pinned apps. All apps in this test have the image me/x */
writeJsonFile(CA_PATHS['pinnedV2'], ['me/x&Delta'=>'me/x&Delta', 'me/x&Alpha'=>false, 'other/x&Alpha'=>'other/x&Alpha']);
eq('a pinned app is in the first section', ['Bravo','Delta','Mike','Yankee','Zulu','Alpha'], browse(['category'=>'Media:']));
writeJsonFile(CA_PATHS['pinnedV2'], ['library/me/x&Alpha'=>'library/me/x&Alpha']);
eq('a new sort order uses the pinned apps of now', ['Zulu','Yankee','Mike','Bravo','Alpha','Delta'], resort('Down'));
unlink(CA_PATHS['pinnedV2']);

/* The favourite changes while a category is open */
foreach (['Other'=>['Zulu','Mike','Delta','Alpha','Yankee','Bravo'], ''=>['Zulu','Mike','Yankee','Delta','Bravo','Alpha']] as $favourite => $expected) {
	$favourites = ["Fav's Repository"];
	browse(['category'=>'Media:']);
	$favourites = array_filter([$favourite]);
	eq("a new sort order uses the favourite of now: '$favourite'", $expected, resort('Down'));
}

$favourites = [];
eq('without a favourite there are only official apps and the rest', ['Mike','Zulu','Alpha','Bravo','Delta','Yankee'], browse(['category'=>'Media:']));
$favourites = ['Other', "Fav's Repository"];
eq('the apps of every favourite repository are in the first section', ['Alpha','Bravo','Delta','Mike','Yankee','Zulu'], browse(['category'=>'Media:']));
$favourites = [];
eq('a category without apps stays empty', [], browse(['category'=>'Nothing:']));
eq('a new sort order keeps it empty', [], resort('Down'));

/* A search. The apps with exactly that name come after the first section, then other names, then other matches */
$favourites = ["Fav's Repository"];
$all = $templates;
$templates = [];
foreach ([
	['Plex', 'Other', 'me', []],
	['A Plex', 'Other', 'me', []],
	['B Plex', 'Pin', 'me', []],
	['C Plex', "Fav's Repository", 'me', []],
	['D Plex', 'Docker', 'me', ['Official'=>true]],
	['Author', 'Other', 'plex', []],
	['Fav Author', "Fav's Repository", 'plex', []],
	['Nothing', 'Docker', 'me', ['Official'=>true]],
] as [$name, $repository, $author, $extra])
	$templates[] = $extra + ['Name'=>$name, 'SortName'=>$name, 'RepoName'=>$repository, 'Repo'=>$repository, 'Author'=>$author, 'Repository'=>'x/'.strtolower(strtr($name, ' ', '-'))] + $all[0];
writeJsonFile(CA_PATHS['pinnedV2'], ['x/b-plex&B Plex'=>'x/b-plex&B Plex']);
$results = fn() => array_column(readJsonFile(CA_PATHS['community-templates-allSearchResults'])['community'], 'Name');
$GLOBALS['sortOrder'] = ['sortBy'=>'Name', 'sortDir'=>'Up'];
$_POST = ['filter'=>'plex'];
get_content();
eq('a search shows pinned, favourite and official apps together first', ['B Plex','C Plex','D Plex','Plex','A Plex','Author','Fav Author'], $results());
function resort_search(string $direction): void { $_POST = ['sortOrder'=>['sortBy'=>'Name', 'sortDir'=>$direction]]; changeSortOrder(); }
resort_search('Down');
eq('a new sort order changes each section of a search by itself', ['D Plex','C Plex','B Plex','Plex','A Plex','Fav Author','Author'], $results());
writeJsonFile(CA_PATHS['pinnedV2'], ['x/a-plex&A Plex'=>'x/a-plex&A Plex', 'x/plex&Plex'=>'x/plex&Plex']);
$favourites = [];
resort_search('Up');
eq('and uses the pinned apps and the favourite of now', ['A Plex','D Plex','Plex','B Plex','C Plex','Author','Fav Author'], $results());
unlink(CA_PATHS['pinnedV2']);
resort_search('Up');
eq('an app with exactly the name goes back to its own section', ['D Plex','Plex','A Plex','B Plex','C Plex','Author','Fav Author'], $results());

/* The letter or date that shows while scrolling */
$caSettings = ['unRaidVersion'=>'7.2.0', 'maxPerPage'=>1];
$list = array_map(fn($name) => ['SortName'=>$name, 'FirstSeen'=>strtotime($name < 'N' ? '2026-03-05' : '2025-03-05')], $up);
$sections = [['name'=>'officialHit','size'=>4], ['name'=>'fullNameHit','size'=>0], ['name'=>'nameHit','size'=>2]];
$sortOrder = ['sortBy'=>'Name', 'sortDir'=>'Up'];
$labels = fn($entries) => array_column($entries, 'l', 'i');
eq('the letters start over in each section', ['b','m','y','z','a','d'], $labels(caBuildAlphaBar($list, $sections)));
eq('one list has each letter once', [0=>'a',1=>'b',2=>'c'], $labels(caBuildAlphaBar(array_map(fn($n) => ['SortName'=>$n], ['a1','b1','c1','c2','c3','c4']))));
$sortOrder = ['sortBy'=>'FirstSeen', 'sortDir'=>'Down'];
eq('the dates start over in each section', [0=>'2026',2=>'2025',4=>'2026'], $labels(caBuildAlphaBar($list, $sections)));
eq('one date for the whole list shows nothing', null, caBuildAlphaBar(array_fill(0, 6, $list[0])));
eq('also when there are sections', null, caBuildAlphaBar(array_fill(0, 6, $list[0]), $sections));
$sortOrder = ['sortBy'=>'Name', 'sortDir'=>'Up'];
$list = array_map(fn($name) => ['SortName'=>$name], ['a', 'z', 'Éa', 'Éb', 'b', 'c']);
eq('apps without a letter at the top of a section get its first letter', [0=>'a',1=>'z',2=>'b',5=>'c'], $labels(caBuildAlphaBar($list, [['size'=>2], ['size'=>4]])));
suite_done();
