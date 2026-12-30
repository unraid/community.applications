<?php
/* Unraid removes a container when another one is added under the same name. So the name on the
   Add Container page must be free, unless the user is installing an app again over its old template.
   Case does not matter: on the flash drive my-Plex.xml and my-plex.xml are the same file. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';

$dir = sys_get_temp_dir().'/canames'.bin2hex(random_bytes(4));
if (! mkdir($dir) || ! mkdir("$dir/templates")) exit(1);
register_shutdown_function(function () use ($dir) {
	array_map('unlink', array_merge(glob("$dir/templates/*"), glob("$dir/*.*")));
	rmdir("$dir/templates");
	rmdir($dir);
});
foreach (['docker.cfg', 'disks.ini', 'mounts.txt', 'var.ini'] as $file) file_put_contents("$dir/$file", 'shareUser="e"');
define('CA_PATHS', ['community-templates-info-full'=>"$dir/docker.cfg", 'dockerSettings'=>"$dir/docker.cfg", 'defaultAppdataPath'=>'/mnt/user/appdata/',
	'dockerManTemplates'=>"$dir/templates", 'dockerSearchActive'=>"$dir/none", 'tempFiles'=>$dir,
	'disksINI'=>"$dir/disks.ini", 'mounts'=>"$dir/mounts.txt", 'unRaidVars'=>"$dir/var.ini"]);
$dockerManPaths = ['templates-user'=>"$dir/templates"];
$caSettings = ['unRaidVersion'=>'6.12.0', 'adjustPorts'=>'no'];

function getFullGlobals() {}
function getPost($name, $default) { return $_POST[$name] ?? $default; }
function postReturn($answer) { $GLOBALS['answer'] = $answer; }
function caIsTemplateWritePath($path) { return true; }
function ca_file_put_contents($file, $content) { return strlen($content); }
/* The stored list is out of date: only a new question to Docker finds the containers. */
function getAllInfo($force = false) { return $force ? array_map(function ($name) { return ['Name'=>$name]; }, $GLOBALS['containers']) : []; }
function caDropInfoCache() {}
function debug($message) {}
function makeXML($template) { $GLOBALS['made'] = $template; return 'xml'; }
function caFindDockerHubResultByRepo($repo) { return null; }
function caDockerHubUrlFromRepo($repo) { return ''; }
function caFetchDockerImageConfig() { return null; }
caTestLoadFunctions('include/helpers.php', ['startsWith', 'searchArray', 'fixAttributes', 'fixHostPath', 'fixPathCase', 'caExtraParameter', 'caExtraNetworkNote']);
caTestLoadFunctions('include/exec.php', ['createXML', 'convert_docker', 'caDockerNameFromRepo']);

function server(array $containers, array $templates): void {
	array_map('unlink', glob(CA_PATHS['dockerManTemplates'].'/*'));
	foreach ($templates as $name) touch(CA_PATHS['dockerManTemplates']."/my-$name.xml");
	$GLOBALS['containers'] = $containers;
}
function appName(string $name, string $type = 'default'): ?string {
	$GLOBALS['made'] = null;
	$GLOBALS['templates'] = [['Name'=>$name, 'Repository'=>'me/app', 'Overview'=>'text', 'Path'=>'/tmp/app.xml']];
	$_POST = ['xml'=>'/tmp/app.xml', 'type'=>$type, 'counted'=>1];
	createXML();
	return $GLOBALS['made']['Name'] ?? null;
}
function hubName(string $repo): ?string {
	$GLOBALS['made'] = null;
	$_POST = ['repo'=>$repo];
	convert_docker();
	return $GLOBALS['made']['Name'] ?? null;
}

/* An app from the feed */
foreach ([
	'nothing has the name'                            => ['Firefox', 'default', [], [], 'Firefox'],
	'a container has the name, in lower case'         => ['plex', 'default', ['plex'], ['plex'], 'plex-1'],
	'a container has the name, with a capital'        => ['Firefox', 'default', ['Firefox'], ['Firefox'], 'Firefox-1'],
	'a container has the name in other case'          => ['Firefox', 'default', ['firefox'], [], 'Firefox-1'],
	'a container without a template has the name'     => ['Firefox', 'default', ['Firefox'], [], 'Firefox-1'],
	'the next name is taken by a container too'       => ['Firefox', 'default', ['Firefox', 'firefox-1'], [], 'Firefox-1-1'],
	'the next name is taken by an old template'       => ['Firefox', 'default', ['Firefox'], ['Firefox', 'Firefox-1'], 'Firefox-1-1'],
	'only an old template has the name'               => ['Firefox', 'default', ['other'], ['Firefox'], 'Firefox'],
	'a second copy is installed'                      => ['Firefox', 'second', ['Firefox'], ['Firefox'], 'Firefox-1'],
	'a second copy is installed and has an old template' => ['Firefox', 'second', ['mine'], ['Firefox'], 'Firefox-1'],
	'a space in the name becomes a dash first'        => ['My App', 'default', ['My-App'], ['My-App'], 'My-App-1'],
] as $case => [$name, $type, $containers, $templates, $expected]) {
	server($containers, $templates);
	eq("feed app: $case", $expected, appName($name, $type));
}

/* An image from Docker Hub. Several can have the same short name. */
server([], []);
$names = [];
foreach (['a/web', 'b/web', 'c/web', 'd/web'] as $repo) {
	$names[] = $name = (string)hubName($repo);
	server(array_merge($GLOBALS['containers'], [$name]), $names);
}
eq('Docker Hub: four images with the same short name all get their own name', ['web', 'web-1', 'web-1-1', 'web-1-1-1'], $names);
server(['Web'], []);
eq('Docker Hub: a container without a template keeps its name', 'web-1', hubName('a/web'));
server([], ['Web']);
eq('Docker Hub: an old template in other case keeps its name', 'web-1', hubName('a/web'));
server(['website'], ['website', 'my-web']);
eq('Docker Hub: a name that only looks similar is free', 'web', hubName('a/web'));
suite_done();
