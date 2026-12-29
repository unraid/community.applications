<?php
// Unraid runs every .page body through Markdown. Something as small as an apostrophe in a comment
// can turn a script tag into text, and then none of the page's code runs.
declare(strict_types=1);

require_once __DIR__ . '/chatty.php';
$include = getenv('CA_TEST_DOCROOT') . '/plugins/dynamix/include';
foreach (['MarkdownInterface', 'Markdown', 'MarkdownExtra'] as $file) require_once "$include/$file.php";

$pages = glob(__DIR__ . '/../source/community.applications/usr/local/emhttp/plugins/community.applications/*.page');
CATest::must('the plugin has .page files', (bool)$pages);
foreach ($pages as $page) {
	[$header, $body] = explode("\n---\n", file_get_contents($page), 2);
	if (preg_match('/^Markdown="?false/m', $header)) {
		CATest::say('  · ' . basename($page) . ' turns Markdown off, so there is nothing to check');
		continue;
	}
	$html = Michelf\MarkdownExtra::defaultTransform($body);
	foreach (['<script', '</script>', '<style', '</style>'] as $tag) {
		CATest::must(basename($page) . ": Markdown keeps every $tag tag", substr_count($html, $tag) === substr_count($body, $tag),
			'Markdown breaks a tag. Look for an apostrophe or other Markdown in a comment.');
	}
	echo 'PASS: ' . basename($page) . " keeps its scripts and styles\n";
}
