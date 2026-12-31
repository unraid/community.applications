<?php
/* Install second is on every copy of an app, not only on the first. A copy can have another tag
   than the feed, or be a branch of the app. It still has to lead to the app in the feed, with all
   of its branches, or a second copy of that copy cannot be installed. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
$dir = sys_get_temp_dir().'/casecond'.bin2hex(random_bytes(4));
mkdir($dir);
touch("$dir/my-app-1.xml");
register_shutdown_function(function () use ($dir) { unlink("$dir/my-app-1.xml"); rmdir($dir); });
define('CA_PATHS', ['dockerManTemplates'=>$dir]);
function readXmlFile($file) { return $GLOBALS['copy'] + ['Name'=>'app-1', 'Overview'=>'Text']; }
function fixDescription($text) { return $text; }
function caIsDockerRunning() { return true; }
function tr($text) { return $text; }
caTestLoadFunctions('include/helpers.php', ['startsWith', 'searchArray', 'caJsArg']);
caTestLoadFunctions('skins/Narrow/skin_helpers.php', ['caBuildActionsContext', 'caProcessDockerTemplate', 'caDockerInstalledName', 'caResolveSelectionState', 'caIsHttpWebUiUrl']);
require_once dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/previous_apps_helpers.php';
$GLOBALS['caSettings'] = ['defaultReinstall'=>'true'];

function feedApp(int $id, string $image, string $url, array $values = []): array {
	return $values + ['ID'=>$id, 'Name'=>'app', 'Repository'=>$image, 'TemplateURL'=>$url, 'Path'=>"/feed/$id.xml", 'Overview'=>'Text', 'Blacklist'=>false, 'Deprecated'=>false];
}
function containers(array $copy): array {
	$image = $copy['Repository'];
	$image = strpos($image, ':', (int)strrpos($image, '/')) ? $image : "$image:latest";
	return [['Name'=>'app-1', 'Image'=>strpos($image, '/') ? $image : "library/$image"]];
}
/* The copies in Installed Apps. */
function listed(array $copy, array $feed): array {
	$GLOBALS['copy'] = $copy;
	$count = 0;
	return PreviousAppsHelpers::collectDockerApplications(true, 'true', '', containers($copy), $count, $feed, [], [], []);
}
/* What Install second does on the card and in the sidebar of a copy. */
function second(array $copy, array $feed): array {
	$apps = listed($copy, $feed);
	$containers = containers($copy);
	eq('the copy is listed with its own name', ['app-1'], array_column($apps, 'Name'));
	if ($apps[0]['ID'] !== false)
		eq('the copy is listed with its own image', $containers[0]['Image'], $apps[0]['Repository']);
	$app = $apps[0] + array_fill_keys(['Language', 'NoInstall', 'Plugin', 'BranchID', 'Blacklist', 'Path'], null);
	$click = function ($actions) { return array_column($actions, 'action', 'text')['Install second'] ?? null; };
	$card = $click(caProcessDockerTemplate($app, $containers, [])[1]);
	[$selected, $name] = caResolveSelectionState($app, $containers);
	return [$card, $click(caBuildActionsContext($app, [$name=>$containers[0]], [], $selected, $name, null))];
}
function installs(int $id): array { return array_fill(0, 2, "popupInstallXML('/feed/$id.xml','second');"); }
function chooses(int $id): array { return array_fill(0, 2, "displayTags('$id',true);"); }

$fixed = [feedApp(1, 'you/other:1', 'other'), feedApp(2, 'me/app:1', 'url')];
eq('the tag of the feed', installs(2), second(['Repository'=>'me/app:1', 'TemplateURL'=>'url'], $fixed));
eq('another tag', installs(2), second(['Repository'=>'me/app:2', 'TemplateURL'=>'url'], $fixed));
eq('no tag', installs(2), second(['Repository'=>'me/app', 'TemplateURL'=>'url'], $fixed));
eq('another tag, without a template URL', installs(2), second(['Repository'=>'me/app:2'], $fixed));
eq('another tag of an image from a registry with a port', installs(3), second(['Repository'=>'host:5000/app:2'], [feedApp(3, 'host:5000/app:1', 'url')]));
eq('another tag of an official image', installs(3), second(['Repository'=>'redis:2'], [feedApp(3, 'redis:1', 'url')]));
eq('the app has moved to another image', installs(2), second(['Repository'=>'me/old', 'TemplateURL'=>'url'], $fixed));

$shared = [feedApp(1, 'me/app', 'first'), feedApp(2, 'me/app', 'second')];
eq('two apps with one image', installs(2), second(['Repository'=>'me/app', 'TemplateURL'=>'second'], $shared));
eq('two apps with one image and another tag', installs(2), second(['Repository'=>'me/app:2', 'TemplateURL'=>'second'], $shared));

// Each branch has only the branches before it in its list, as in the real feed.
$branches = [feedApp(4, 'me/app', 'url', ['BranchID'=>[5, 6]]), feedApp(5, 'me/app:beta', 'url', ['BranchName'=>'beta']), feedApp(6, 'me/app:dev', 'url', ['BranchName'=>'dev', 'BranchID'=>[5]])];
foreach (['me/app', 'me/app:beta', 'me/app:dev', 'me/app:other'] as $image)
	foreach (['its'=>'url', 'an old'=>'gone', 'no'=>''] as $which => $url)
		eq("an app with branches: $image, with $which template URL", chooses(4), second(['Repository'=>$image, 'TemplateURL'=>$url], $branches));

// Apps that have one image and differ only by the tag. The first one must not stand in for another.
$games = [feedApp(1, 'games/steam:one', 'one', ['Blacklist'=>true]), feedApp(2, 'games/steam:two', 'two')];
eq('one of many apps with an image', installs(2), second(['Repository'=>'games/steam:two', 'TemplateURL'=>'two'], $games));
eq('one of many apps with an image, without a template URL', installs(2), second(['Repository'=>'games/steam:two'], $games));
eq('an app that is gone, when others have its image', [null, null], second(['Repository'=>'games/steam:old', 'TemplateURL'=>'gone'], $games));
eq('it does not get the flags of another app', false, listed(['Repository'=>'games/steam:old', 'TemplateURL'=>'gone'], $games)[0]['Blacklist'] ?? false);
eq('two feed apps without a template URL are two apps', [null, null], second(['Repository'=>'games/steam:old'], [feedApp(1, 'games/steam:one', ''), feedApp(2, 'games/steam:two', '')]));
$noUrl = [feedApp(4, 'me/app:stable', '', ['BranchID'=>[5]]), feedApp(5, 'me/app:beta', '', ['BranchName'=>'beta'])];
eq('an app and its branch without a template URL are one app', chooses(4), second(['Repository'=>'me/app:other'], $noUrl));
eq('they and another app without a template URL are two apps', [null, null], second(['Repository'=>'me/app:other'], array_merge($noUrl, [feedApp(6, 'me/app:own', '')])));
eq('feed apps with one template URL are one app', installs(1), second(['Repository'=>'me/app:other'], [feedApp(1, 'me/app:1', 'url'), feedApp(2, 'me/app:2', 'url')]));
eq('the app without a tag is the one for another tag', installs(2), second(['Repository'=>'me/app:2'], [feedApp(1, 'me/app:1', 'one'), feedApp(2, 'me/app', 'two')]));

// A branch can have other flags than its app. A copy has the flags of the branch that it runs.
function flags(array $copy, array $feed): array {
	$app = listed($copy, $feed)[0];
	return [$app['Blacklist'], $app['Deprecated'], $app['ModeratorComment'] ?? null];
}
// The app has another branch before this one, and another app has the same image with flags of its own.
function branchWith(array $values, array $app = [], string $image = 'me/app', string $tag = 'beta'): array {
	return [
		feedApp(4, $image, 'url', $app + ['BranchID'=>[5, 6]]),
		feedApp(5, 'me/app:dev', 'url', ['BranchName'=>'dev', 'ModeratorComment'=>'Another branch']),
		feedApp(6, "me/app:$tag", 'url', $values + ['BranchName'=>$tag, 'BranchID'=>[5]]),
	];
}
$old = branchWith(['Deprecated'=>true, 'ModeratorComment'=>'Use the app']);
foreach (['its'=>'url', 'no'=>''] as $which => $url) {
	$beta = ['Repository'=>'me/app:beta', 'TemplateURL'=>$url];
	eq("a deprecated branch, with $which template URL", [false, true, 'Use the app'], flags($beta, $old));
	eq("it still offers all branches, with $which template URL", chooses(4), second($beta, $old));
	eq("a blacklisted branch, with $which template URL", [true, false, null], flags($beta, branchWith(['Blacklist'=>true])));
	eq("a good branch of a blacklisted app, with $which template URL", [false, false, null], flags($beta, branchWith(['Blacklist'=>'false'], ['Blacklist'=>true])));
	eq("a branch that the moderators blacklisted, with $which template URL", [true, false, 'Malware'], flags($beta, branchWith(['Blacklist'=>'false', 'CABlacklist'=>true, 'ModeratorComment'=>'Malware'])));
	eq("a good branch of a deprecated app, with $which template URL", [false, false, null], flags($beta, branchWith(['Deprecated'=>'false'], ['Deprecated'=>true, 'ModeratorComment'=>'Old'])));
	eq("the app of a deprecated branch, with $which template URL", [false, false, null], flags(['Repository'=>'me/app', 'TemplateURL'=>$url], $old));
}
$other = feedApp(1, 'me/app:beta', 'other', ['Blacklist'=>true]);
eq('another app with the image of a branch', [false, true, 'Use the app'], flags(['Repository'=>'me/app:beta', 'TemplateURL'=>'url'], array_merge([$other], $old)));
eq('no tag is the branch latest', [false, true, 'Old'], flags(['Repository'=>'me/app'], branchWith(['Deprecated'=>true, 'ModeratorComment'=>'Old'], [], 'me/app:stable', 'latest')));
eq('an app with the image of one of its branches', [false, false, null], flags(['Repository'=>'me/app:beta'], branchWith(['Deprecated'=>true], [], 'me/app:beta')));
eq('a feed app without a usable image does not matter', [false, true, 'Use the app'], flags(['Repository'=>'me/app:beta'], array_merge([['Repository'=>[]] + feedApp(1, '', 'other')], $old)));
eq('a saved template with a BranchID of its own', ['app-1'], array_column(listed(['Repository'=>'me/app', 'BranchID'=>'5'], [feedApp(1, 'me/app:latest', 'one'), feedApp(2, 'me/app:2', 'two')]), 'Name'));
$count = 0;
$GLOBALS['copy'] = ['Repository'=>'me/app:beta'];
eq('Action Centre lists a deprecated branch', ['app-1'], array_column(PreviousAppsHelpers::collectDockerApplications(true, 'action', '', containers($copy), $count, $old, [], [], []), 'Name'));

eq('an app that is not in the feed', [null, null], second(['Repository'=>'my/own', 'TemplateURL'=>'mine'], $fixed));
eq('an image with a longer name is another app', [null, null], second(['Repository'=>'me/app2'], $fixed));

// Previously Installed uses the same lookup. One bad template must not break the whole list.
function previous(array $copy, array $feed): array {
	$GLOBALS['copy'] = $copy;
	$count = 0;
	return array_column(PreviousAppsHelpers::collectDockerApplications(true, '', '', [], $count, $feed, [], [], []), 'ID', 'Name');
}
$plugin = ['ID'=>9, 'Name'=>'plugin', 'Plugin'=>true, 'Overview'=>'Text', 'Blacklist'=>false, 'Deprecated'=>false];
eq('Previously Installed: a template without an image is found by its template URL', ['app-1'=>2], previous(['Repository'=>null, 'TemplateURL'=>'url'], array_merge([$plugin], $fixed)));
eq('Previously Installed: a template without an image or a template URL is not in the feed', ['app-1'=>false], previous(['Repository'=>null], array_merge([$plugin], $fixed)));
eq('Previously Installed: a branch leads to its app', ['app-1'=>4], previous(['Repository'=>'me/app:dev'], $branches));
eq('Previously Installed: an app that is gone, when others have its image', ['app-1'=>false], previous(['Repository'=>'games/steam:old'], $games));
eq('Previously Installed: a deprecated branch is listed', ['app-1'=>4], previous(['Repository'=>'me/app:beta'], $old));
eq('Previously Installed: a blacklisted branch is not listed', [], previous(['Repository'=>'me/app:beta', 'TemplateURL'=>'url'], branchWith(['Blacklist'=>true])));
eq('Previously Installed: a template without an image, of an app with branches', ['app-1'=>4], previous(['Repository'=>null, 'TemplateURL'=>'url'], $old));
suite_done();
