<?php
/* An image with the tag :latest and the same image without a tag are one app, so a pin finds either.
   So are app, library/app and _/app, the ways to write an official image. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
$plugin = dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications';
$file = tempnam(sys_get_temp_dir(), 'ca-pins-');
register_shutdown_function(fn() => unlink($file));
define('CA_PATHS', ['pinnedV2'=>$file]);

function readJsonFile($file) { return json_decode(file_get_contents($file), true) ?: []; }
function writeJsonFile($file, $value) { file_put_contents($file, json_encode($value)); }
function getPost($name, $default) { return $_POST[$name] ?? $default; }
function tr($text) { return $text; }
function caFavouriteRepos(): array { return $GLOBALS['favourites'] ?? []; }
function postReturn($value) { $GLOBALS['response'] = $value; }
caTestLoadFunctions('include/helpers.php', ['mySort','searchText','searchArray','caHtml']);
/* They are missing when this test runs on the code from before the fix. */
if (str_contains(file_get_contents("$plugin/include/helpers.php"), 'function caPinKey(')) caTestLoadFunctions('include/helpers.php', ['caPinKey','caPinnedApps']);
caTestLoadFunctions('include/exec.php', ['pinApp']);
caTestLoadFunctions('skins/Narrow/skin_helpers.php', ['caResolvePinnedState','caPinnedBadge']);
require_once "$plugin/include/pinned_apps_helpers.php";
require_once "$plugin/include/get_content_helpers.php";

function pins(string ...$pins): void { writeJsonFile(CA_PATHS['pinnedV2'], array_combine($pins, $pins)); }
function app(string $repository, array $extra = []): array { return $extra + ['Name'=>'App', 'SortName'=>'App', 'Repository'=>$repository, 'RepoName'=>'Other', 'Compatible'=>true]; }
function press(string $repository): array { $_POST = ['repository'=>$repository, 'name'=>'App']; pinApp(); return array_keys(readJsonFile(CA_PATHS['pinnedV2'])); }
$sortOrder = ['sortBy'=>'Name', 'sortDir'=>'Up'];

foreach ([
	['me/app:latest', 'me/app', true],
	['me/app', 'me/app:latest', true],
	['me/app', 'me/app', true],
	['me/app:latest', 'me/app:latest', true],
	['library/app:latest', 'app', true],
	['app', 'library/app:latest', true],
	['_/app', 'app:latest', true],
	['app', '_/app', true],
	['_/app:latest', 'library/app', true],
	['library/app', '_/app', true],
	['library/app', 'me/app', false],
	['me_/app', 'app', false],
	['me/app:latest', 'me/app:stable', false],
	['me/app', 'me/app:stable', false],
	['me/app:stable', 'me/app', false],
	['me/app:stable', 'me/app:stable', true],
	['host:5000/me/app', 'host:5000/me/app:latest', true],
	['me/app', 'ghcr.io/me/app', false],
] as [$pin, $image, $same]) {
	pins("$pin&App");
	$is = $same ? 'finds' : 'does not find';
	$templates = [app('me/first'), app($image)];
	eq("the Pinned Apps page: a pin of $pin $is $image", $same ? $image : null, PinnedAppsHelpers::findPinnedTemplate($templates, "$pin&App", false)['Repository'] ?? null);
	if (! function_exists('caPinKey')) continue;
	$buckets = ['nameHit'=>[app($image)]];
	GetContentHelpers::sortSearchResultsBuckets($buckets, '');
	eq("the first section: a pin of $pin $is $image", $same ? 1 : 0, count($buckets['officialHit']));
	$template = app($image);
	caResolvePinnedState($template, caPinnedApps());
	eq("the Pin button: a pin of $pin $is $image", $same ? 'pinned' : 'unpinned', $template['pinnedClass']);
	eq("the marker of $pin ".($same ? 'is also that of' : 'is not that of')." $image", $same, str_contains(caPinnedBadge(app($pin)), "data-pindata='".caHtml($template['pinKey'])."'"));
	eq("pressing Pin on $image with a pin of $pin", $same ? [] : ["$pin&App", "$image&App"], press($image));
}

if (! function_exists('caPinKey')) suite_done();
pins('me/app&Other');
ok('another name of the same image is another app', ! isset(caPinnedApps()[caPinKey('me/app', 'App')]));
pins('me/app&App', 'me/app:latest&App', 'me/other&App');
eq('unpin removes both forms, and no other app', ['me/other&App'], press('me/app'));
eq('a pin is saved as it was given', ['me/other&App', 'me/app:latest&App'], press('me/app:latest'));
eq('and the page is told that apps are pinned', ['status'=>true], $response);

$templates = [app('me/app:latest'), app('me/app')];
eq('when both are in the feed the pinned one wins', 'me/app', PinnedAppsHelpers::findPinnedTemplate($templates, 'me/app&App', false)['Repository']);
$templates = [app('app:latest'), app('app')];
eq('also for an official image, which is saved with library/', 'app', PinnedAppsHelpers::findPinnedTemplate($templates, 'library/app&App', false)['Repository']);
$templates = [app('me/app', ['Blacklist'=>true]), app('me/app', ['Compatible'=>false]), app('me/app', ['Deprecated'=>true]), app('me/app:latest')];
eq('blacklisted, incompatible and deprecated apps are skipped', 'me/app:latest', PinnedAppsHelpers::findPinnedTemplate($templates, 'me/app&App', true, true)['Repository']);
writeJsonFile(CA_PATHS['pinnedV2'], ['me/app&App'=>false, 'broken'=>'broken']);
eq('a broken saved pin is ignored', [], caPinnedApps());
suite_done();
