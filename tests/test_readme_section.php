<?php
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/load_functions.php';
$feed = tempnam(sys_get_temp_dir(), 'ca-readme-');
register_shutdown_function(static function () use ($feed) { unlink($feed); });
define('CA_PATHS', ['community-templates-info' => $feed]);
$version = filemtime($feed);
caTestLoadFunctions('skins/Narrow/skin_helpers.php', ['caBuildReadmeSectionDiv']);

function readmeAttribute(string $html, string $name): string {
	preg_match('/'.preg_quote($name, '/')."='([^']*)'/", $html, $match);
	return html_entity_decode($match[1] ?? '', ENT_QUOTES);
}
foreach ([
	'https://raw.githubusercontent.com/alice/project/master/README.md',
	'https://raw.githubusercontent.com/alice/project/0/README.md',
	'https://raw.githubusercontent.com/alice/0/main/README.md',
	'https://raw.githubusercontent.com/bob/another/develop/docs/readme.md',
	'https://raw.githubusercontent.com/bob/another/develop/docs/README',
	'https://raw.githubusercontent.com/bob/another/develop/docs/readme',
	'https://raw.githubusercontent.com/team/project/refs/heads/feature/docs/README.md',
] as $url) {
	$html = caBuildReadmeSectionDiv(['ReadMe' => $url]);
	eq('raw URL preserves exact path', $url.'?v='.$version, readmeAttribute($html, 'data-readme-url'));
	eq('raw URL has no branch fallback', '', readmeAttribute($html, 'data-readme-url-fallback'));
}
$url = 'https://raw.githubusercontent.com/team/project/dev/docs/README.md?x=1&y=2#intro';
$html = caBuildReadmeSectionDiv(['ReadMe' => $url]);
eq('query retained and fragment omitted from fetch', 'https://raw.githubusercontent.com/team/project/dev/docs/README.md?x=1&y=2&v='.$version, readmeAttribute($html, 'data-readme-url'));
eq('ReadMe link opens in-app viewer', '#', readmeAttribute($html, 'href'));
eq('original ReadMe URL retained for new-tab control', $url, readmeAttribute($html, 'data-readme-web-url'));
foreach (['https://github.com/team/project', 'https://github.com/team/project#readme'] as $url) {
	$html = caBuildReadmeSectionDiv(['ReadMe' => $url]);
	eq('GitHub main retained', 'https://raw.githubusercontent.com/team/project/main/README.md?v='.$version, readmeAttribute($html, 'data-readme-url'));
	eq('GitHub master fallback retained', 'https://raw.githubusercontent.com/team/project/master/README.md?v='.$version, readmeAttribute($html, 'data-readme-url-fallback'));
}
foreach ([
 'https://github.com/unraid/community.applications/blob/next/README.md' => 'https://raw.githubusercontent.com/unraid/community.applications/next/README.md',
 'https://github.com/team/project/blob/main/README.md' => 'https://raw.githubusercontent.com/team/project/main/README.md',
 'https://github.com/team/project/blob/main/docs/README' => 'https://raw.githubusercontent.com/team/project/main/docs/README',
 'https://github.com/team/project/blob/main/docs/readme' => 'https://raw.githubusercontent.com/team/project/main/docs/readme',
 'https://www.github.com/team/project/blob/develop/docs/README.md' => 'https://raw.githubusercontent.com/team/project/develop/docs/README.md',
 'https://github.com/team/project/blob/feature/docs/README.md?plain=1#intro' => 'https://raw.githubusercontent.com/team/project/feature/docs/README.md?plain=1',
] as $url => $raw) {
 $html = caBuildReadmeSectionDiv(['ReadMe' => $url]);
 eq('GitHub file preserves branch and path', $raw.(str_contains($raw, '?') ? '&' : '?').'v='.$version, readmeAttribute($html, 'data-readme-url'));
 eq('explicit GitHub file has no unrelated branch fallback', '', readmeAttribute($html, 'data-readme-url-fallback'));
 eq('GitHub ReadMe link opens in-app viewer', '#', readmeAttribute($html, 'href'));
 eq('original GitHub URL retained for new-tab control', $url, readmeAttribute($html, 'data-readme-web-url'));
}
foreach (['', 'https://example.com/team/project/main/README.md', 'https://raw.githubusercontent.com.evil.example/team/project/main/README.md', 'http://raw.githubusercontent.com/team/project/main/README.md', 'https://raw.githubusercontent.com/team/project/README.md', 'https://raw.githubusercontent.com/team/project/main/file.txt'] as $url) {
	eq('unsupported link stays external', '', caBuildReadmeSectionDiv(['ReadMe' => $url]));
}
$url = "https://github.com/team/project/blob/main/README.md#' onmouseover='alert(1)<svg onload=alert(2)>";
$html = caBuildReadmeSectionDiv(['ReadMe' => $url]);
$document = new DOMDocument();
@$document->loadHTML('<!doctype html><html><body>'.$html.'</body></html>', LIBXML_NONET);
$section = $document->getElementsByTagName('div')->item(0);
eq('inline README keeps the original URL as data', $url, $section->getAttribute('data-readme-web-url'));
eq('inline README URL cannot add an event attribute', false, $section->hasAttribute('onmouseover'));
eq('inline README URL cannot add HTML elements', 0, $document->getElementsByTagName('svg')->length);
suite_done();
