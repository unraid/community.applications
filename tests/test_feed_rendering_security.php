<?php
/* Feed and installed-container values must stay inside their display contexts. */
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/load_functions.php';

function validURL($url) { return str_starts_with($url, 'https://'); }
function caIsDockerRunning() { return true; }
function caDockerInstalledName($template, $info) { return 'sample'; }
function searchArray($items, $key, $value) { return 0; }

caTestLoadFunctions('include/helpers.php', ['caJsArg']);
caTestLoadFunctions('skins/Narrow/skin_helpers.php', [
	'caBuildRepoDonationSection', 'caBuildActionsContext', 'caProcessDockerTemplate',
]);
$helperSource = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin_helpers.php');
if (str_contains($helperSource, 'function caIsHttpWebUiUrl(')) {
	caTestLoadFunctions('skins/Narrow/skin_helpers.php', ['caIsHttpWebUiUrl']);
}

$donation = caBuildRepoDonationSection([
	'DonateLink' => 'https://example.com/donate',
	'DonateText' => '<img src=x> A & B',
]);
ok('donation label is text', str_contains($donation, '&lt;img src=x&gt; A &amp; B'));
ok('donation label creates no image', !str_contains($donation, '<img'));

$url = "https://example.com/');window.x=1;//?x=<tag>&y=\"quoted\"";
$tsUrl = "https://example.com/ts');window.x=1;//";
$info = ['sample' => ['Name' => 'sample', 'url' => $url, 'TSurl' => $tsUrl, 'running' => true, 'template' => '']];
$template = [
	'Name' => 'sample', 'Repository' => 'example/sample:latest',
	'Language' => false, 'NoInstall' => false, 'Plugin' => false,
	'Blacklist' => false, 'ID' => false, 'InstallPath' => false,
];
$GLOBALS['caSettings'] = ['NoInstalls' => false, 'defaultReinstall' => 'false'];
$expected = [
	'WebUI' => "openNewWindow(".caJsArg($url).",'_blank');",
	'TS WebUI' => "openNewWindow(".caJsArg($tsUrl).",'_blank');",
];

$sidebarTemplate = $template;
$sidebar = caBuildActionsContext($sidebarTemplate, $info, [], true, 'sample', null);
$cardInfo = [array_values($info)[0]];
[$cardTemplate, $card] = caProcessDockerTemplate($template, $cardInfo, []);
foreach (['sidebar' => $sidebar, 'card' => $card] as $surface => $actions) {
	foreach ($expected as $label => $action) {
		$matching = array_values(array_filter($actions, fn($item) => ($item['text'] ?? '') === $label));
		eq("$surface $label keeps URL in one argument", $action, $matching[0]['action'] ?? null);
	}
}

if (function_exists('caIsHttpWebUiUrl')) {
	ok('local HTTP WebUI remains allowed', caIsHttpWebUiUrl('http://127.0.0.1:8080/'));
	ok('local HTTPS WebUI remains allowed', caIsHttpWebUiUrl('https://tower.local/'));
	ok('script URL is rejected', !caIsHttpWebUiUrl('javascript:alert(1)'));
	ok('leading whitespace cannot hide a script URL', !caIsHttpWebUiUrl(' javascript:alert(1)'));
}

$info['sample']['url'] = 'javascript:alert(1)';
$info['sample']['TSurl'] = 'data:text/html,<script>alert(1)</script>';
$cardInfo = [array_values($info)[0]];
$sidebar = caBuildActionsContext($sidebarTemplate, $info, [], true, 'sample', null);
[$cardTemplate, $card] = caProcessDockerTemplate($template, $cardInfo, []);
foreach (['sidebar' => $sidebar, 'card' => $card] as $surface => $actions) {
	ok("$surface rejects script destinations", !array_filter($actions, fn($item) => in_array($item['text'] ?? '', ['WebUI', 'TS WebUI'], true)));
}

$info['sample']['TSurl'] = 'http://127.0.0.1:8080/';
$cardInfo = [array_values($info)[0]];
$sidebar = caBuildActionsContext($sidebarTemplate, $info, [], true, 'sample', null);
[$cardTemplate, $card] = caProcessDockerTemplate($template, $cardInfo, []);
foreach (['sidebar' => $sidebar, 'card' => $card] as $surface => $actions) {
	ok("$surface keeps valid TS WebUI with invalid main URL", (bool)array_filter($actions, fn($item) => ($item['text'] ?? '') === 'TS WebUI'));
}

// Buttons for a removed container, from Previous Apps and from a store app with a saved template.
if (!function_exists('readXmlFile')) {
	function readXmlFile($path) { return ['Name' => 'sample', 'Repository' => 'example/sample:latest']; }
}
if (!defined('CA_PATHS')) define('CA_PATHS', ['dockerManTemplates' => sys_get_temp_dir().'/ca-buttons-'.getmypid()]);
$saved = CA_PATHS['dockerManTemplates'].'/my-sample.xml';
@mkdir(dirname($saved), 0777, true);
touch($saved);
$GLOBALS['caSettings'] += ['hideIncompatible' => 'true', 'hideDeprecated' => 'true'];
foreach (['previous app' => '/boot/my-sample.xml', 'store app' => false] as $surface => $installPath) {
	$removed = ['ID' => 5, 'Path' => '/default.xml', 'InstallPath' => $installPath, 'Compatible' => true, 'Deprecated' => false] + $template;
	$actions = array_values(array_filter(caBuildActionsContext($removed, [], [], null, null, null), fn($item) => empty($item['divider'])));
	eq("$surface buttons", [
		['Reinstall', 'reinstallDocker("sample");'],
		['Edit', "popupInstallXML('".($installPath ?: $saved)."','user');"],
		['Default Install', "popupInstallXML('/default.xml','default');"],
	], array_map(fn($item) => [$item['text'], $item['action']], array_slice($actions, 0, 3)));
}
unlink($saved);
@rmdir(dirname($saved));

suite_done();
