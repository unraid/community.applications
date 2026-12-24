<?php
require_once __DIR__ . '/lib.php';

// Exercise the production language selection without rendering a whole popup.
$source = file_get_contents(dirname(__DIR__) . '/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin.php');
$start = strpos($source, '$RecommendedLanguage = ');
$end = $start === false ? false : strpos($source, 'if ( ! $RecommendedWho )', $start);
if ($end === false) throw new RuntimeException('Missing spotlight language block');
$block = substr($source, $start, $end - $start);

$warnings = [];
set_error_handler(function($severity, $message) use (&$warnings) {
	$warnings[] = $message;
	return true;
});

$english = ['en_US' => 'English'];
$cases = [
	'missing translation uses English' => [['locale' => 'el_GR'], $english, 'English'],
	'available translation is used' => [['locale' => 'el_GR'], $english + ['el_GR' => 'Greek'], 'Greek'],
	'empty translation uses English' => [['locale' => 'el_GR'], $english + ['el_GR' => ''], 'English'],
	'blank locale uses English' => [['locale' => ''], $english, 'English'],
	'unset locale uses English' => [[], $english, 'English'],
	'no usable text is empty' => [['locale' => 'el_GR'], ['fr_FR' => 'French'], ''],
];
foreach ($cases as $name => [$session, $RecommendedReason, $expected]) {
	$_SESSION = $session;
	$warnings = [];
	eval($block);
	eq($name, $expected, $RecommendedReason[$RecommendedLanguage] ?? null);
	eq("{$name} without PHP warnings", [], $warnings);
}
restore_error_handler();
suite_done();
