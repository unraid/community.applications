<?php
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/load_functions.php';
$feed = tempnam(sys_get_temp_dir(), 'ca-readme-');
register_shutdown_function(static function () use ($feed) { unlink($feed); });
$cacheDir = sys_get_temp_dir().'/ca-readme-section-'.bin2hex(random_bytes(6));
mkdir($cacheDir);
register_shutdown_function(static function () use ($cacheDir) { array_map('unlink', glob($cacheDir.'/*')); rmdir($cacheDir); });
define('CA_PATHS', ['community-templates-info' => $feed, 'templates-community' => $cacheDir]);
$version = filemtime($feed);
caTestLoadFunctions('include/helpers.php', ['caGithubReadmeCachePath', 'caGithubRepository']);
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
eq('raw ReadMe URL opens as its GitHub page in a new tab', 'https://github.com/team/project/blob/dev/docs/README.md#intro', readmeAttribute($html, 'data-readme-web-url'));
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
foreach (['', 'https://example.com/team/project/main/README.md', 'https://raw.githubusercontent.com.evil.example/team/project/main/README.md', 'http://raw.githubusercontent.com/team/project/main/README.md', 'https://raw.githubusercontent.com/team/project/README.md'] as $url) {
	eq('unsupported link stays external', '', caBuildReadmeSectionDiv(['ReadMe' => $url]));
}
eq('any file on GitHub is accepted', 'https://raw.githubusercontent.com/team/project/main/UNRAID.md?v='.$version, readmeAttribute(caBuildReadmeSectionDiv(['ReadMe' => 'https://raw.githubusercontent.com/team/project/main/UNRAID.md']), 'data-readme-url'));
$url = "https://github.com/team/project/blob/main/README.md#' onmouseover='alert(1)<svg onload=alert(2)>";
$html = caBuildReadmeSectionDiv(['ReadMe' => $url]);
$document = new DOMDocument();
@$document->loadHTML('<!doctype html><html><body>'.$html.'</body></html>', LIBXML_NONET);
$section = $document->getElementsByTagName('div')->item(0);
eq('inline README keeps the original URL as data', $url, $section->getAttribute('data-readme-web-url'));
eq('inline README URL cannot add an event attribute', false, $section->hasAttribute('onmouseover'));
eq('inline README URL cannot add HTML elements', 0, $document->getElementsByTagName('svg')->length);

// No ReadMe in the template: use README.md from the root of the repository.
$auto = 'https://raw.githubusercontent.com/team/project/HEAD/README.md';
$html = caBuildReadmeSectionDiv(['Project' => 'https://github.com/team/project/tree/dev']);
eq('GitHub project falls back to its root README.md', $auto, readmeAttribute($html, 'data-readme-url'));
eq('root README has no branch fallback', '', readmeAttribute($html, 'data-readme-url-fallback'));
eq('root README links to the repository', 'https://github.com/team/project#readme', readmeAttribute($html, 'data-readme-web-url'));
eq('root README is marked so an empty result hides the section', '1', readmeAttribute($html, 'data-readme-auto'));
$plugin = ['Plugin' => true, 'PluginURL' => 'https://raw.githubusercontent.com/alice/plug/refs/heads/main/a.plg', 'Project' => 'https://github.com/team/project'];
eq('plugins use PluginURL, not Project', 'https://raw.githubusercontent.com/alice/plug/HEAD/README.md', readmeAttribute(caBuildReadmeSectionDiv($plugin), 'data-readme-url'));
eq('plugin hosted elsewhere has no README', '', caBuildReadmeSectionDiv(['PluginURL' => 'https://example.com/a.plg'] + $plugin));
eq('project hosted elsewhere has no README', '', caBuildReadmeSectionDiv(['Project' => 'https://example.com/team/project']));
$explicit = caBuildReadmeSectionDiv(['ReadMe' => 'https://github.com/team/project', 'Project' => 'https://github.com/other/app']);
eq('a ReadMe in the template wins', 'https://raw.githubusercontent.com/team/project/main/README.md?v='.$version, readmeAttribute($explicit, 'data-readme-url'));
eq('a ReadMe in the template is not marked as a lookup', '', readmeAttribute($explicit, 'data-readme-auto'));
file_put_contents(caGithubReadmeCachePath($auto), '# Hi');
ok('cached README keeps the section', caBuildReadmeSectionDiv(['Project' => 'https://github.com/team/project']) !== '');
file_put_contents(caGithubReadmeCachePath($auto), '');
clearstatcache();
eq('known missing README adds no section', '', caBuildReadmeSectionDiv(['Project' => 'https://github.com/team/project']));
foreach ([
	'https://github.com/example/project' => ['example', 'project'],
	'https://www.github.com/example/project.git' => ['example', 'project'],
	'https://github.com/example/project/tree/main/sub' => ['example', 'project'],
	'https://raw.githubusercontent.com/example/project/refs/heads/main/foo.plg' => ['example', 'project'],
	'https://github.com.evil.test/example/project' => null,
	'https://user@github.com/example/project' => null,
	'https://github.com/example' => null,
	'https://gitlab.com/example/project' => null,
] as $url => $repository) eq("repository of $url", $repository, caGithubRepository($url));
suite_done();
