<?php
/* Unraid stores whether an update is available by the image and tag that a container runs. The
   Action Centre must look that up, not the tag that the feed has for the app. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
$dir = sys_get_temp_dir().'/caaction'.bin2hex(random_bytes(4));
mkdir($dir);
touch("$dir/my-app.xml");
register_shutdown_function(function () use ($dir) { unlink("$dir/my-app.xml"); rmdir($dir); });
define('CA_PATHS', ['dockerManTemplates'=>$dir]);
function readXmlFile($file) { return ['Name'=>'app', 'Repository'=>$GLOBALS['image'], 'Overview'=>'Text']; }
function fixDescription($text) { return $text; }
caTestLoadFunctions('include/helpers.php', ['startsWith', 'searchArray']);
require_once dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/previous_apps_helpers.php';

/* The apps that the Action Centre lists, as [image, has an update]. */
function listed(string $image, ?string $feed, array $updates): array {
	$GLOBALS['image'] = $image;
	$running = strpos($image, ':', (int)strrpos($image, '/')) ? $image : "$image:latest";
	$running = strpos($running, '/') ? $running : "library/$running";
	$count = 0;
	$apps = PreviousAppsHelpers::collectDockerApplications(true, 'action', '', [['Name'=>'app', 'Image'=>$running]], $count,
		$feed ? [['Name'=>'app', 'Repository'=>$feed, 'ID'=>0, 'Overview'=>'Text']] : [], [], [], array_map(function ($status) { return ['status'=>$status]; }, $updates));
	return [$count, array_column($apps, 'Repository')];
}
foreach ([
	'the tag of the feed has an update'                     => ['me/app', 'me/app', ['me/app:latest'=>'false'], true],
	'the tag of the feed is up to date'                     => ['me/app', 'me/app', ['me/app:latest'=>'true'], false],
	'another tag has an update'                             => ['me/app:develop', 'me/app', ['me/app:develop'=>'false'], true],
	'another tag is up to date, but latest has an update'   => ['me/app:develop', 'me/app', ['me/app:develop'=>'true', 'me/app:latest'=>'false'], false],
	'another tag than the feed has an update'               => ['me/app:2', 'me/app:1', ['me/app:2'=>'false'], true],
	'an app that is not in the feed has an update'          => ['me/app:develop', null, ['me/app:develop'=>'false'], true],
	'a registry with a port'                                => ['host:5000/app', 'host:5000/app', ['host:5000/app:latest'=>'false'], true],
	'an official Docker image'                              => ['redis', 'redis', ['library/redis:latest'=>'false'], true],
	'Unraid has not checked the image'                      => ['me/app', 'me/app', [], false],
] as $case => [$image, $feed, $updates, $update]) {
	[$count, $apps] = listed($image, $feed, $updates);
	eq("$case: number of updates", $update ? 1 : 0, $count);
	eq("$case: apps in the list", $update ? 1 : 0, count($apps));
}
suite_done();
