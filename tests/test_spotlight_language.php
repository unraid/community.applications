<?php
require_once __DIR__ . '/lib.php';

// Render the production spotlight block without building a whole popup.
$source = file_get_contents(dirname(__DIR__) . '/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin.php');
$start = strpos($source, 'if ( $RecommendedReason) {');
$end = $start === false ? false : strpos($source, 'if ( $Screenshot || $Photo || $Video) {', $start);
if ($end === false) throw new RuntimeException('Missing spotlight block');
$block = substr($source, $start, $end - $start);

$warnings = [];
set_error_handler(function($severity, $message) use (&$warnings) {
	$warnings[] = $message;
	return true;
});

$caPaths = ['SpotlightIcon' => 'icon.png'];
$RecommendedDate = 0;
$RecommendedWho = 'Tester';
$english = ['en_US' => 'English'];
$cases = [
	'missing translation uses English' => [['locale' => 'el_GR'], $english, 'English'],
	'available translation is used' => [['locale' => 'el_GR'], $english + ['el_GR' => 'Greek'], 'Greek'],
	'empty translation uses English' => [['locale' => 'el_GR'], $english + ['el_GR' => ''], 'English'],
	'blank locale uses English' => [['locale' => ''], $english, 'English'],
	'unset locale uses English' => [[], $english, 'English'],
	'search link is kept in English fallback' => [
		['locale' => 'el_GR'],
		['en_US' => 'Try //Plex\\\\ now'],
		'Try <a style=cursor:pointer; onclick=doSidebarSearch(&quot;Plex&quot;);>Plex</a> now',
	],
	'no usable text is empty' => [['locale' => 'el_GR'], ['fr_FR' => 'French'], ''],
];
foreach ($cases as $name => [$session, $RecommendedReason, $expected]) {
	$_SESSION = $session;
	$warnings = [];
	$card = '';
	eval($block);
	preg_match("~<div class='spotlightMessage'>(.*?)</div>~s", $card, $message);
	eq($name, $expected, $message[1] ?? null);
	eq("{$name} without PHP warnings", [], $warnings);
}
restore_error_handler();
suite_done();
