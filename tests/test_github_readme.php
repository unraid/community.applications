<?php
/* README lookup through the GitHub API. HTTP is a stub; nothing is contacted. */
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/load_functions.php';
$dir = sys_get_temp_dir().'/ca-github-readme-'.bin2hex(random_bytes(6));
mkdir($dir);
register_shutdown_function(static function () use ($dir) { array_map('unlink', glob($dir.'/*')); rmdir($dir); });
define('CA_PATHS', ['templates-community' => $dir]);
function startsWith($haystack, $needle) { return strncmp($haystack, $needle, strlen($needle)) === 0; }
function ca_file_put_contents($path, $contents) { return file_put_contents($path, $contents); }
function caRegistryHttp($url, $headers) {
	$GLOBALS['requests'][] = $url;
	return array_shift($GLOBALS['responses']);
}
caTestLoadFunctions('include/helpers.php', ['caGithubReadmeCachePath', 'caFetchGithubReadme']);

function response(int $status, $body = '', string $redirect = ''): array {
	return ['status' => $status, 'redirect' => $redirect, 'body' => is_array($body) ? json_encode($body) : $body];
}
function readmeFile(string $name, string $content = "# Hi"): array {
	return response(200, ['name' => $name, 'encoding' => 'base64', 'content' => chunk_split(base64_encode($content), 60, "\n"),
		'download_url' => "https://raw.githubusercontent.com/o/r/dev/docs/$name"]);
}
/* Look the same repository up twice and return [result, requests made, requests after the first]. */
function lookup(string $repo, array $responses): array {
	$GLOBALS['responses'] = $responses;
	$GLOBALS['requests'] = [];
	$url = "https://api.github.com/repos/o/$repo/readme";
	$first = caFetchGithubReadme($url);
	$made = $GLOBALS['requests'];
	caFetchGithubReadme($url);
	return [$first, $made, count($GLOBALS['requests']) - count($made)];
}
$none = ['content' => '', 'url' => ''];

[$result, $made, $again] = lookup('found', [readmeFile('ReadMe.md')]);
eq('README and the file it came from', ['content' => '# Hi', 'url' => 'https://raw.githubusercontent.com/o/r/dev/docs/ReadMe.md'], $result);
eq('found README is cached', [1, 0], [count($made), $again]);

[$result, , $again] = lookup('missing', [response(404)]);
eq('missing README', $none, $result);
eq('missing README is cached', 0, $again);

[$result, , $again] = lookup('rst', [readmeFile('README.rst')]);
eq('unsupported format counts as no README', $none, $result);
eq('unsupported format is cached', 0, $again);

[$result, $made] = lookup('renamed', [response(301, '', 'https://api.github.com/repositories/1/readme'), readmeFile('README')]);
eq('renamed repository is followed', '# Hi', $result['content']);
eq('rename uses the API address', 'https://api.github.com/repositories/1/readme', $made[1]);

[$result, $made] = lookup('elsewhere', [response(302, '', 'https://example.com/readme')]);
eq('redirect away from the API is refused', $none, $result);
eq('redirect target is not contacted', 1, count($made));

foreach (['ratelimit' => response(403), 'offline' => null, 'garbage' => response(200, 'not json')] as $repo => $failure) {
	[$result, , $again] = lookup($repo, [$failure, response(404)]);
	eq("$repo gives no README", $none, $result);
	eq("$repo is retried next time", 1, $again);
}
suite_done();
