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

suite_done();
