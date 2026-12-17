<?php
/* README.md from the root of an app's repository. HTTP is a stub; nothing is contacted. */
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/load_functions.php';
$dir = sys_get_temp_dir().'/ca-github-readme-'.bin2hex(random_bytes(6));
mkdir($dir);
register_shutdown_function(static function () use ($dir) { array_map('unlink', glob($dir.'/*')); rmdir($dir); });
define('CA_PATHS', ['templates-community' => $dir]);
function ca_file_put_contents($path, $contents) { return file_put_contents($path, $contents); }
function caRegistryHttp($url, $headers) {
	$GLOBALS['requests'][] = $url;
	return array_shift($GLOBALS['responses']);
}
caTestLoadFunctions('include/helpers.php', ['caGithubReadmeCachePath', 'caFetchGithubReadme']);

/* Ask for the same README twice and return [first result, second result, requests made]. */
function lookup(string $repo, array $responses): array {
	$GLOBALS['responses'] = $responses;
	$GLOBALS['requests'] = [];
	$url = "https://raw.githubusercontent.com/o/$repo/HEAD/README.md";
	$results = [caFetchGithubReadme($url), caFetchGithubReadme($url)];
	eq("$repo asks for the root README.md", $url, $GLOBALS['requests'][0]);
	return [$results[0], $results[1], count($GLOBALS['requests'])];
}
$found = ['status' => 200, 'body' => "# Hi\n", 'redirect' => ''];
$missing = ['status' => 404, 'body' => '404: Not Found', 'redirect' => ''];
eq('found README is cached', ['# Hi', '# Hi', 1], lookup('found', [$found]));
eq('missing README is cached', ['', '', 1], lookup('missing', [$missing]));
eq('blank README counts as missing', ['', '', 1], lookup('blank', [['body' => " \n"] + $found]));
eq('network error is retried', ['', '# Hi', 2], lookup('offline', [null, $found]));
eq('server error is retried', ['', '# Hi', 2], lookup('busy', [['status' => 429] + $missing, $found]));
suite_done();
