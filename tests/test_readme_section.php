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
	'https://raw.githubusercontent.com/team/project/refs/heads/feature/docs/README.md',
] as $url) {
	$html = caBuildReadmeSectionDiv(['ReadMe' => $url]);
	eq('raw URL preserves exact path', $url.'?v='.$version, readmeAttribute($html, 'data-readme-url'));
	eq('raw URL has no branch fallback', '', readmeAttribute($html, 'data-readme-url-fallback'));
}
$url = 'https://raw.githubusercontent.com/team/project/dev/docs/README.md?x=1&y=2#intro';
$html = caBuildReadmeSectionDiv(['ReadMe' => $url]);
eq('query retained and fragment omitted from fetch', 'https://raw.githubusercontent.com/team/project/dev/docs/README.md?x=1&y=2&v='.$version, readmeAttribute($html, 'data-readme-url'));
eq('web link retains original URL', $url, readmeAttribute($html, 'href'));
foreach (['https://github.com/team/project', 'https://github.com/team/project#readme', 'https://github.com/team/project/blob/main/README.md'] as $url) {
	$html = caBuildReadmeSectionDiv(['ReadMe' => $url]);
	eq('GitHub main retained', 'https://raw.githubusercontent.com/team/project/main/README.md?v='.$version, readmeAttribute($html, 'data-readme-url'));
	eq('GitHub master fallback retained', 'https://raw.githubusercontent.com/team/project/master/README.md?v='.$version, readmeAttribute($html, 'data-readme-url-fallback'));
}
foreach (['', 'https://example.com/team/project/main/README.md', 'https://raw.githubusercontent.com.evil.example/team/project/main/README.md', 'http://raw.githubusercontent.com/team/project/main/README.md', 'https://raw.githubusercontent.com/team/project/README.md', 'https://raw.githubusercontent.com/team/project/main/file.txt'] as $url) {
	eq('unsupported link stays external', '', caBuildReadmeSectionDiv(['ReadMe' => $url]));
}
suite_done();
