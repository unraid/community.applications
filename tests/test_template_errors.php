<?php
/* Statistics, Template Errors: which plugins and docker images are listed as duplicates. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
caTestLoadFunctions('include/exec.php', ['showModeration','caPluginFileDuplicates','caDockerImageDuplicates']);

define('CA_PATHS', ['fixedTemplates_txt'=>'fixed', 'pluginDupes'=>'dupes', 'community-templates-info'=>'templates']);
$files = ['dupes'=>['same.plg'=>1, 'gone.plg'=>1]];
$reads = [];
function tr($text) { return $text; }
function getPost($name, $default) { return $name === 'script' ? 'Fixed' : $default; }
function readJsonFile($file, $default = []) { $GLOBALS['reads'][] = $file; return $GLOBALS['files'][$file] ?? $default; }
function postReturn($value) { $GLOBALS['response'] = $value; }

$app = fn($name, $image, $more = []) => ['Name'=>$name, 'RepoName'=>"Repo $name", 'Author'=>"Author $name", 'Repository'=>$image] + $more;
$GLOBALS['templates'] = [
	$app('A', 'one/app'),
	$app('B', 'lscr.io/one/app:latest'),
	$app('C', 'ghcr.io/one/app'),
	$app('D', 'one/app:beta'),
	$app('E', 'two/app'),
	$app('F', 'two/app', ['Blacklist'=>true]),
	$app('G', 'three/app'),
	$app('H', 'three/app', ['Deprecated'=>true]),
	$app('I', 'four/app'),
	$app('J', 'four/app', ['BranchName'=>'beta']),
	$app('K', 'five/app'),
	$app('L', 'five/app:latest'),
	$app('M', 'five/app', ['Blacklist'=>true]),
	['Name'=>'French', 'Language'=>'French', 'Repository'=>'one/app'],
	$app('N', 'six/app'),
	['Name'=>'German', 'Language'=>'German', 'Repository'=>'six/app'],
	['Name'=>'P1', 'Author'=>'X', 'PluginURL'=>'https://a/same.plg'],
	['Name'=>'P2', 'Author'=>'Y', 'PluginURL'=>'https://b/same.plg'],
	['Name'=>'P3', 'Author'=>'Z', 'PluginURL'=>'https://b/other.plg'],
];
showModeration();
$data = $response['data'];
$listed = array_map(fn($line) => substr($line, -1), $data['duplicateRepos']);
eq('images used more than once are listed, whatever the registry or :latest', ['A','B','C','K','L','M','N'], $listed);
eq('a language pack counts as a use but is not listed', [true, false], [in_array('N', $listed, true), in_array('n', $listed, true)]);
eq('the line keeps its registry but not :latest', 'Duplicated Template: Repo B - lscr.io/one/app - B', $data['duplicateRepos'][1]);
eq('plugins that share a file name', [
	['filename'=>'same.plg', 'entries'=>['X - P1','Y - P2']],
	['filename'=>'gone.plg', 'entries'=>[]],
], $data['pluginDupes']);
eq('the templates are not read from disk again', false, in_array('templates', $reads, true));

/* The nested loop this replaced took seconds with this many apps. */
$many = [];
for ($i = 0; $i < 6000; $i++) $many[] = $app("N$i", "many/app".($i % 5900));
$start = hrtime(true);
eq('6000 apps give the right number', 200, count(caDockerImageDuplicates($many)));
eq('6000 apps take well under a second', true, (hrtime(true) - $start) / 1e9 < 0.5);
suite_done();
