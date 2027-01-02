<?php
/* A Docker Hub card shows what Docker Hub returned, also when Apps has the same image. Its Install
   button carries the description to the template, and any text must arrive there unchanged. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';

$dir = sys_get_temp_dir().'/cahub'.bin2hex(random_bytes(4));
if (! mkdir($dir)) exit(1);
register_shutdown_function(fn() => rmdir($dir));
define('CA_PATHS', ['community-templates-info-full'=>__FILE__, 'dockerSearchActive'=>"$dir/none", 'tempFiles'=>$dir]);
$dockerManPaths = ['templates-user'=>$dir];

function tr($text) { return $text; }
function validURL($url) { return true; }
function postReturn($answer) { $GLOBALS['answer'] = $answer; }
function ca_file_put_contents($file, $content) { return strlen($content); }
function getAllInfo($force = false) { return []; }
function caDropInfoCache() {}
function makeXML($template) { $GLOBALS['made'] = $template; return 'xml'; }
function caFindDockerHubResultByRepo($repo) { return null; }
function caDockerHubUrlFromRepo($repo) { return ''; }
function caFetchDockerImageConfig() { return null; }
caTestLoadFunctions('include/helpers.php', ['getPost', 'caHtml', 'caPinKey']);
caTestLoadFunctions('include/exec.php', ['convert_docker', 'caDockerNameFromRepo']);
caTestLoadFunctions('skins/Narrow/skin_helpers.php', ['caDockerHubImage', 'caAppsByImage', 'buildDockerHubResult', 'caDockerInstallButton', 'caBuildBottomLineSection', 'caRenderFavouriteSpan', 'caRenderPinnedSpan']);

$hub = fn(string $description, string $repo = 'me/app') => ['Repository'=>$repo, 'Name'=>'app', 'Description'=>$description, 'IconFA'=>'docker', 'ID'=>3];

/* The attributes of the button, read the way a browser reads them after displayCard() made one line of the card. */
$button = function (array $result): array {
	$page = new DOMDocument();
	$page->loadHTML('<?xml encoding="utf-8"?>'.str_replace(["\t", "\n"], "", caDockerInstallButton($result)));
	$found = [];
	foreach ($page->getElementsByTagName('div')->item(0)->attributes as $attribute) $found[$attribute->name] = $attribute->value;
	return $found;
};

foreach ([
	'an emoji'         => '🧾 (PHP) InvoiceShelf invoicing app ready in one command',
	'plus signs'       => 'C++ tools, 1 + 1',
	'percent signs'    => '100% free %20 %41',
	'quotes'           => "It's \"quoted\" \\' here",
	'HTML'             => "' onclick='alert(1)'><script>alert(1)</script>",
	'an entity'        => '&lt;b&gt; &#39;',
	'a line and a tab' => "first\nsecond\tthird",
] as $case => $text) {
	$attributes = $button(buildDockerHubResult($hub($text), [], false));
	eq("$case: the button has no other attributes", ['class', 'data-repo', 'data-description'], array_keys($attributes));
	$_POST = ['repo'=>$attributes['data-repo'], 'hubDescription'=>$attributes['data-description']];
	convert_docker();
	eq("$case: the template gets the same text", str_replace('&', '&amp;', $text), explode("\n\nConverted By", $made['Overview'])[0]);
	eq("$case: the template gets the image", 'me/app', $made['Repository']);
}

/* A browser reads a plain carriage return as a line break, so it is written as an entity too. */
ok('a carriage return stays what it is', str_contains(caDockerInstallButton(['dockerDescription'=>"a\r\nb"]), "'a&#13;&#10;b'"));

$empty = buildDockerHubResult($hub(''), [], false);
eq('no description: the card says so', 'No description present', $empty['Description']);
eq('no description: the button does not', '', $button($empty)['data-description']);

$app = fn(string $repository, string $name = 'My App', array $more = []) => $more + ['Repository'=>$repository, 'Name'=>$name, 'Icon'=>'icon.png', 'Overview'=>'From Apps', 'ID'=>9, 'TemplateURL'=>"https://example.com/$name.xml", 'Deprecated'=>false, 'Blacklist'=>false];
$result = buildDockerHubResult($hub('From Docker Hub'), caAppsByImage([$app('me/app:latest')]), false);
eq('also in Apps: the card keeps the text and icon of Docker Hub', ['From Docker Hub', 'docker', 3], [$result['Description'], $result['IconFA'], $result['ID']]);
ok('also in Apps: the card can still be installed', $result['dockerInstall']);

$linked = fn(string $repo, array $templates) => buildDockerHubResult($hub('', $repo), caAppsByImage($templates), false)['caTemplateName'] ?? null;
foreach ([
	'the same image'                       => ['me/app', [$app('me/app')], 'My App'],
	'the latest tag'                       => ['me/app', [$app('me/app:latest')], 'My App'],
	'another tag'                          => ['me/app', [$app('me/app:1.2')], 'My App'],
	'a digest'                             => ['me/app', [$app('me/app:1.2@sha256:01ab')], 'My App'],
	'the address of Docker Hub'            => ['me/app', [$app('docker.io/me/app')], 'My App'],
	'an official image'                    => ['nginx', [$app('library/nginx')], 'My App'],
	'the latest tag before another one'    => ['me/app', [$app('me/app:beta', 'Beta'), $app('me/app', 'Stable')], 'Stable'],
	'a deprecated app before a good one'   => ['me/app', [$app('me/app', 'Old', ['Deprecated'=>true]), $app('me/app', 'New')], 'New'],
	'only a deprecated app'                => ['me/app', [$app('me/app', 'Old', ['Deprecated'=>true])], null],
	'only a blacklisted app'               => ['me/app', [$app('me/app', 'Bad', ['Blacklist'=>true])], null],
	'an app without an address'            => ['me/app', [$app('me/app', 'Own', ['TemplateURL'=>''])], null],
	'the same name in another registry'    => ['me/app', [$app('ghcr.io/me/app')], null],
	'the same name of another owner'       => ['me/app', [$app('you/app')], null],
	'a plugin'                             => ['me/app', [$app('me/app', 'Plugin', ['Plugin'=>true])], null],
] as $case => [$repo, $templates, $expected]) eq("Show in Apps with $case", $expected, $linked($repo, $templates));

$card = function (array $result): array {
	preg_match_all("~<div class='caButton [^>]*>([^<]*)</div>~", caBuildBottomLineSection($result, '', null, '', '', 'app', '')[1], $found);
	return $found[1];
};
$result['DockerHub'] = 'https://hub.docker.com/r/me/app/';
eq('the card of an image in Apps has its own button for that', ['Docker Hub', 'Similar', 'Show in Apps'], $card($result));
eq('the card of another image does not', ['Docker Hub', 'Similar'], $card(['DockerHub'=>$result['DockerHub']] + buildDockerHubResult($hub(''), [], false)));
ok('installs turned off: no Install button', ! buildDockerHubResult($hub(''), [], true)['dockerInstall']);
suite_done();
