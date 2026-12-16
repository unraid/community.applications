<?php
namespace CAReadmeCacheKey;

require_once __DIR__ . '/lib.php';

function loadFunction(string $relative, string $name): void {
	$base = dirname(__DIR__) . '/source/community.applications/usr/local/emhttp/plugins/community.applications/';
	$source = file_get_contents($base . $relative);
	if (!preg_match('/^function '.preg_quote($name, '/').'\(.*?^}/ms', $source, $match)) {
		throw new \RuntimeException("Missing production function: {$name}");
	}
	eval('namespace CAReadmeCacheKey;' . $match[0]);
}

function getPost($name, $default = '') { return $GLOBALS['request'][$name] ?? $default; }
function caIsPublicHttpUrl($url): bool { return str_starts_with($url, 'https://raw.githubusercontent.com/'); }
function tr($value) { return $value; }
function postReturn($result): void { $GLOBALS['response'] = $result; }
function caFetchCachedSource($url, $name): string {
	$GLOBALS['names'][] = $name;
	return $GLOBALS['cache'][$name] ??= "from {$url}";
}

loadFunction('include/helpers.php', 'alphaNumeric');
loadFunction('include/exec.php', 'caFetchSidebarSource');

$GLOBALS['cache'] = [];
$GLOBALS['names'] = [];
foreach (['Foo-Bar', 'FooBar'] as $index => $app) {
	$GLOBALS['request'] = [
		'url' => 'https://raw.githubusercontent.com/example/repo/main/docs/'.($index ? 'README' : 'README.md'),
		'repoName' => 'example',
		'appName' => $app,
		'kind' => 'readme',
	];
	caFetchSidebarSource();
	\eq('README fetch succeeds', true, $GLOBALS['response']['ok']);
	\eq('README body matches its source', 'from '.$GLOBALS['request']['url'], $GLOBALS['response']['content']);
}
\eq('distinct URLs cannot share a normalized cache slot', true, $GLOBALS['names'][0] !== $GLOBALS['names'][1]);

$GLOBALS['request']['appName'] = 'Foo-Bar';
caFetchSidebarSource();
\eq('repeat source reuses its cache slot', $GLOBALS['names'][1], $GLOBALS['names'][2]);
\suite_done();
