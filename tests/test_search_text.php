<?php
/* get_content with a search: extra spaces do not matter, and the results of the last search are only
   used in a category, or for the repositories, when they are for the same text. */
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/load_functions.php';

$dir = sys_get_temp_dir().'/casearch'.bin2hex(random_bytes(4));
if (! mkdir($dir)) exit(1);
register_shutdown_function(function () use ($dir) {
	array_map('unlink', glob("$dir/*"));
	rmdir($dir);
});
$paths = [];
foreach (['community-templates-info', 'pinnedV2', 'community-templates-displayed', 'community-templates-allSearchResults', 'community-templates-catSearchResults',
	'repositoriesDisplayed', 'repositoryList', 'dockerSearchActive', 'startupDisplayed', 'homeSectionIDs'] as $name) $paths[$name] = "$dir/$name";
define('CA_PATHS', $paths);
touch(CA_PATHS['community-templates-info']);

/* The parts of CA that this test does not need. */
function getPost($name, $default) { return $_POST[$name] ?? $default; }
function postReturn($answer) { $GLOBALS['answer'] = $answer; }
function changeMax($max) {}
function display_apps() { return []; }
function tr($text) { return $text; }
function versionCheck($template) { return true; }
function addMissingVars($template) { return $template; }
function debug($message) {}
function caFavouriteRepos(): array { return $GLOBALS['favourites'] ?? []; }
function readJsonFile($file) { return is_file($file) ? json_decode(file_get_contents($file), true) : []; }
function writeJsonFile($file, $content) { file_put_contents($file, json_encode($content)); }
function mySort(&$list) { usort($list, fn($a, $b) => strcasecmp($a['SortName'], $b['SortName'])); }
caTestLoadFunctions('include/helpers.php', ['caPinKey', 'caPinnedApps', 'startsWith', 'endsWith', 'searchText', 'filterMatch', 'caStartupDisplayed']);
caTestLoadFunctions('include/exec.php', ['displayRepositories', 'caSortRepositories']);
/* get_content loads its helpers from its own folder */
$include = dirname(__DIR__) . '/source/community.applications/usr/local/emhttp/plugins/community.applications/include';
preg_match('/^function get_content\(.*?^\}/ms', file_get_contents("$include/exec.php"), $source);
eval(str_replace('__DIR__', var_export($include, true), $source[0]));

$caSettings = ['hideDeprecated' => 'false', 'hideIncompatible' => 'false', 'maxPerPage' => 24];
$templates = [];
foreach ([['A Plex Tools Extra', 'Tools:', 'Three'], ['Emby', 'Media:', 'Two'], ['Plex Tools', 'Media:', "One's Repository"]] as [$name, $category, $repository])
	$templates[] = ['Name' => $name, 'SortName' => $name, 'Category' => $category, 'RepoName' => $repository, 'Repo' => $repository, 'Author' => 'me',
		'Repository' => 'me/'.strtolower(strtr($name, ' ', '-')), 'Overview' => 'text', 'Path' => "/$name.xml", 'ExtraSearchTerms' => '', 'Language' => '',
		'Blacklist' => false, 'Deprecated' => false, 'Compatible' => true, 'Displayable' => true, 'Private' => false, 'Plugin' => false];
writeJsonFile(CA_PATHS['repositoryList'], array_fill_keys(array_column($templates, 'RepoName'), ['icon' => 'x']));

function saved(string $name, string $field = 'Name'): array { return array_column(readJsonFile(CA_PATHS[$name])['community'] ?? [], $field); }
function open_page(array $post): void {
	$_POST = $post;
	$GLOBALS['answer'] = null;
	get_content();
}
function search(string $text): array { open_page(['filter' => $text]); return saved('community-templates-allSearchResults'); }
function in_media(string $text): array { open_page(['category' => 'Media:', 'filter' => $text]); return isset($GLOBALS['answer']['script']) ? ['error'] : saved('community-templates-catSearchResults'); }
function repositories(string $text): array { open_page(['category' => 'repos', 'filter' => $text]); return saved('repositoriesDisplayed', 'RepoName'); }

/* Extra spaces */
foreach (['plex tools' => ['Plex Tools', 'A Plex Tools Extra'], "One's Repository" => ['Plex Tools']] as $text => $expected)
	foreach ([$text, str_replace(' ', '  ', $text), " $text "] as $typed) eq("search for '$typed'", $expected, search($typed));
open_page(['filter' => '  ']);
eq('only spaces is not a search', 3, count(saved('community-templates-displayed')));
ok('and leaves no search results', ! is_file(CA_PATHS['community-templates-allSearchResults']));

/* The last search in a category */
eq('text in a category before any search', ['Emby'], in_media('emby'));
search('plex tools');
eq('the last search in a category', ['Plex Tools'], in_media('plex tools'));
eq('the same text with extra spaces', ['Plex Tools'], in_media(' plex  tools'));
eq('other text in a category', ['Emby'], in_media('emby'));
search('nothing has this');
eq('a search without results stays empty in a category, without an error', [], in_media('nothing has this'));

/* The repositories of the last search */
$all = ["One's Repository", 'Three', 'Two'];
open_page(['category' => '']);
eq('all repositories', $all, repositories(''));
open_page(['category' => 'Media:']);
eq('text after a category', ['Two'], repositories('emby'));
search('emby');
eq('the repositories of the last search', ['Two'], repositories('emby'));
eq('other text', ["One's Repository", 'Three'], repositories('plex'));
eq('text that nothing has', [], repositories('nothing has this'));
/* The apps shown before the search are not all apps, for example those of a category or of Home. In a new tab there are none */
foreach (['a category' => [$templates[1]], 'Home' => [$templates[2]], 'nothing' => null] as $before => $shown) {
	@unlink(CA_PATHS['community-templates-displayed']);
	if ($shown) writeJsonFile(CA_PATHS['community-templates-displayed'], ['community' => $shown]);
	search('emby');
	eq("all repositories when the text of a search after $before was cleared", $all, repositories(''));
	eq("and again after $before", $all, repositories(''));
}
search('plex');
$templates[1]['Displayable'] = false;
eq('an app that is not shown does not count', [], repositories('emby'));
$templates[1]['Displayable'] = true;
/* "Show in Apps" writes the apps without the text */
unlink(CA_PATHS['community-templates-allSearchResults']);
writeJsonFile(CA_PATHS['community-templates-displayed'], ['community' => [$templates[1]]]);
eq('after Show in Apps, with its text', ['Two'], repositories('emby'));
eq('after Show in Apps, with other text', ["One's Repository", 'Three'], repositories('plex'));

/* Names, authors and repositories first. Everything else with All Results, or when nothing was found */
$templates[0]['Overview'] = 'works with emby';
$templates[2]['ExtraSearchTerms'] = 'movies';
eq('a search looks at names', ['Emby'], search('emby'));
eq('All Results would find more', true, $answer['moreResults']);
eq('and says so', false, $answer['allResults']);
open_page(['filter' => 'emby', 'searchAllResults' => 'yes']);
eq('All Results looks at everything', ['Emby', 'A Plex Tools Extra'], saved('community-templates-allSearchResults'));
eq('and says so', true, $answer['allResults']);
eq('everything is used when no name matches', ['Plex Tools'], search('movies'));
eq('and the page is told', true, $answer['allResults']);
eq('an author counts as a name', 3, count(search('me')));
eq('so nothing else is needed', false, $answer['allResults']);
eq('nothing at all', [], search('nothing has this'));
eq('so All Results has nothing more', false, $answer['moreResults']);
eq('a name that is nowhere else', ['A Plex Tools Extra'], search('extra'));
eq('has nothing more either', false, $answer['moreResults']);
open_page(['category' => 'Media:', 'filter' => 'emby']);
ok('a category says nothing about All Results', ! isset($answer['allResults']) && ! isset($answer['moreResults']));
repositories('emby');
ok('nor do the repositories', ! isset($answer['allResults']) && ! isset($answer['moreResults']));
/* A category opened before the search of all apps has answered, or after it failed */
@unlink(CA_PATHS['community-templates-allSearchResults']);
eq('a category looks at everything when no name matches', ['Plex Tools'], in_media('movies'));
eq('and the page is told', true, $answer['allResults'] ?? null);
@unlink(CA_PATHS['community-templates-allSearchResults']);
@unlink(CA_PATHS['community-templates-displayed']);
eq('the repositories do so too', ["One's Repository"], repositories('movies'));
eq('and tell the page as well', true, $answer['allResults'] ?? null);
$templates[2]['Overview'] = 'an extra';
eq('not when a name in another category matches', [], in_media('extra'));
$templates[2]['Overview'] = 'text';
search('emby');
open_page(['category' => 'Tools:', 'filter' => 'emby']);
eq('a category does not add apps that the search did not find', [], saved('community-templates-catSearchResults'));
$templates[1]['Repository'] = 'https://example.com/mail.plg'; // the address of a plugin does not have to contain its name
foreach (['emby two', 'one plex', 'plex tools one', 'me', 'emby', 'plex-tools', 'tools - plex'] as $text) {
	$limited = search($text);
	open_page(['filter' => $text, 'searchAllResults' => 'yes']);
	ok("All Results keeps every app that '$text' found", $limited && ! array_diff($limited, saved('community-templates-allSearchResults')));
}
eq('a hyphen counts as a space', ['Plex Tools', 'A Plex Tools Extra'], search('plex-tools'));
$caSettings['searchLimitToName'] = 'no';
eq('the old setting is ignored', ['Emby'], search('emby'));

suite_done();
