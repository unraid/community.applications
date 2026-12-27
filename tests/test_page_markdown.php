<?php
// Unraid runs every .page body through Markdown. Something as small as an apostrophe in a comment
// can turn a script tag into text, and then none of the page's code runs.
declare(strict_types=1);

$include = getenv('CA_TEST_DOCROOT') . '/plugins/dynamix/include';
foreach (['MarkdownInterface', 'Markdown', 'MarkdownExtra'] as $file) require_once "$include/$file.php";

$pages = glob(__DIR__ . '/../source/community.applications/usr/local/emhttp/plugins/community.applications/*.page');
if (!$pages) throw new RuntimeException('No pages found');
foreach ($pages as $page) {
	[$header, $body] = explode("\n---\n", file_get_contents($page), 2);
	if (preg_match('/^Markdown="?false/m', $header)) continue;
	$html = Michelf\MarkdownExtra::defaultTransform($body);
	foreach (['<script', '</script>', '<style', '</style>'] as $tag) {
		if (substr_count($html, $tag) !== substr_count($body, $tag)) {
			throw new RuntimeException(basename($page) . ": Markdown breaks a $tag tag. Look for an apostrophe or other Markdown in a comment.");
		}
	}
	echo 'PASS: ' . basename($page) . " keeps its scripts and styles\n";
}
