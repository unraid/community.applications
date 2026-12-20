<?php
/* Release notes and commit history from GitHub: what is requested, and that
   nothing, including a failure, is requested twice. */
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/load_functions.php';
$cacheDir = sys_get_temp_dir().'/ca-history-'.bin2hex(random_bytes(6));
mkdir($cacheDir);
register_shutdown_function(static function () use ($cacheDir) { array_map('unlink', glob($cacheDir.'/*')); rmdir($cacheDir); });
if (!defined('CA_PATHS')) define('CA_PATHS', ['templates-community' => $cacheDir]);

$requests = [];
$answers = [];
function caRegistryHttp($url, $headers) {
	$GLOBALS['requests'][] = $url;
	$answer = $GLOBALS['answers'][$url] ?? null;
	return $answer === null ? null : $answer + ['status' => 200, 'body' => '', 'redirect' => '', 'auth' => null];
}
function caRegistryImageConfig($repository) { $GLOBALS['requests'][] = "image $repository"; return $GLOBALS['imageConfig'] ?? null; }
if (!function_exists('ca_file_put_contents')) { function ca_file_put_contents($path, $data) { return file_put_contents($path, $data); } }
function postReturn($value) { $GLOBALS['returned'] = $value; }
function getPost($name, $default) { return $_POST[$name] ?? $default; }
caTestLoadFunctions('include/helpers.php', ['caGithubRepository', 'caGithubFeed', 'caGithubReleases', 'caRegistryReference', 'caProjectMatchesImage', 'caContainerReleases', 'caGithubApiCommits', 'caGithubFeedCommits', 'caPluginCommits']);
caTestLoadFunctions('include/exec.php', ['caFetchPluginCommits']);

function requestsFor(callable $run): array {
	$GLOBALS['requests'] = [];
	$result = $run();
	return [$result, $GLOBALS['requests']];
}
$entry = static fn($title, $html, $url) => "<entry><title>$title</title><link href=\"$url\"/><updated>2026-12-08T18:36:06Z</updated><author><name>alice</name></author><content type=\"html\">".htmlspecialchars($html)."</content></entry>";
$feed = static fn($entries) => ['body' => '<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom">'.$entries.'</feed>'];
$api = static fn($repo, $branch = '') => "https://api.github.com/repos/$repo/commits?per_page=100".($branch === '' ? '' : "&sha=$branch");
$apiCommits = ['body' => json_encode([['html_url' => 'https://github.com/alice/plug/commit/abc', 'author' => ['login' => 'alice'], 'commit' => ['message' => "fix: one\n\nmore text", 'author' => ['name' => 'A'], 'committer' => ['date' => '2026-12-08T18:36:06Z']]]])];

// Commits
$plg = 'https://raw.githubusercontent.com/alice/plug/main/a.plg';
$answers = [$api('alice/plug', 'main') => $apiCommits];
[$found, $asked] = requestsFor(static fn() => caPluginCommits($plg));
eq('commits come from the branch of the plg', [$api('alice/plug', 'main')], $asked);
eq('commit fields', ['title' => 'fix: one', 'body' => 'more text', 'author' => 'alice', 'url' => 'https://github.com/alice/plug/commit/abc', 'time' => strtotime('2026-12-08T18:36:06Z')], $found['commits'][0] ?? null);
eq('link to all commits', 'https://github.com/alice/plug/commits/main', $found['url'] ?? null);
[$again, $asked] = requestsFor(static fn() => caPluginCommits($plg));
eq('second look asks nothing', [], $asked);
eq('second look is the same', $found, $again);

foreach ([
	'https://raw.githubusercontent.com/b/refs/refs/heads/dev/a.plg' => $api('b/refs', 'dev'),
	'https://github.com/b/raw/raw/dev/a.plg' => $api('b/raw', 'dev'),
	'https://github.com/b/release/releases/latest/download/a.plg' => $api('b/release'),
	'https://raw.githubusercontent.com/b/odd/..%2f..%2fx/a.plg' => $api('b/odd'),
	'https://raw.githubusercontent.com/b/space/next/My%20Plugin/a.plg' => $api('b/space', 'next'),
	'https://github.com/b/double/raw/main/davfs2//a.plg' => $api('b/double', 'main'),
	'https://raw.githubusercontent.com/b/dots/next/../x/a.plg' => $api('b/dots', 'next'),
] as $url => $expected) {
	[, $asked] = requestsFor(static fn() => caPluginCommits($url));
	eq("first request for $url", $expected, $asked[0] ?? null);
}
$answers = [$api('c/gone', 'old') => ['status' => 404], $api('c/gone') => $apiCommits];
eq('a missing branch uses the default branch', 'https://github.com/c/gone/commits', caPluginCommits('https://raw.githubusercontent.com/c/gone/old/a.plg')['url'] ?? null);
// Branches with a slash in their name
$slash = 'https://raw.githubusercontent.com/m/slash/refs/heads/release/1.x/plugins/a.plg';
$lookup = 'https://github.com/m/slash/commits/release/1.x/plugins.atom';
$named = static fn($title) => ['body' => '<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom"><title>'.$title.'</title></feed>'];
$answers = [$api('m/slash', 'release') => ['status' => 404], $lookup => $named('Recent Commits to slash:release/1.x'), $api('m/slash', 'release%2F1.x') => $apiCommits];
[$found, $asked] = requestsFor(static fn() => caPluginCommits($slash));
eq('a branch with a slash is found with two API requests', [$api('m/slash', 'release'), $lookup, $api('m/slash', 'release%2F1.x')], $asked);
eq('its commits page', 'https://github.com/m/slash/commits/release/1.x', $found['url'] ?? null);
[, $asked] = requestsFor(static fn() => caPluginCommits($slash));
eq('a branch with a slash is cached', [], $asked);
[, $asked] = requestsFor(static fn() => caPluginCommits(str_replace('1.x', '2.x', $slash)));
ok('another branch with the same start has its own cache', count($asked) > 0);
$answers = [$api('m/other', 'old') => ['status' => 404], 'https://github.com/m/other/commits/old/plugins.atom' => $named('Recent Commits to other:unrelated'), $api('m/other') => $apiCommits];
eq('a branch that is not in the address is not used', 'https://github.com/m/other/commits', caPluginCommits('https://raw.githubusercontent.com/m/other/old/plugins/a.plg')['url'] ?? null);
$answers = [$api('m/folder', 'main') => $apiCommits];
[$found, $asked] = requestsFor(static fn() => caPluginCommits('https://raw.githubusercontent.com/m/folder/main/plugins/a.plg'));
eq('a plg in a folder still needs one request', [[$api('m/folder', 'main')], 'https://github.com/m/folder/commits/main'], [$asked, $found['url'] ?? null]);

$answers = [$api('d/limit', 'main') => ['status' => 403], 'https://github.com/d/limit/commits/main.atom' => $feed($entry(' feat: x ', "<pre>feat: x &amp; y\n\nbody</pre>", 'https://github.com/d/limit/commit/1'))];
$found = caPluginCommits('https://raw.githubusercontent.com/d/limit/main/a.plg');
eq('the feed takes over when the API limit is used up', ['feat: x & y', 'body'], [$found['commits'][0]['title'] ?? null, $found['commits'][0]['body'] ?? null]);
$answers = [];
$down = 'https://raw.githubusercontent.com/e/down/main/a.plg';
[$found, $asked] = requestsFor(static fn() => caPluginCommits($down));
eq('nothing found', null, $found);
ok('both sources were asked', count($asked) === 2);
[, $asked] = requestsFor(static fn() => caPluginCommits($down));
eq('a failure is not asked for again', [], $asked);
foreach (['', 'https://example.com/a/b/main/a.plg', 'http://192.168.1.1/a/b/a.plg', 'https://user@github.com/a/b/raw/main/a.plg'] as $url) {
	[$found, $asked] = requestsFor(static fn() => caPluginCommits($url));
	eq("no request for '$url'", [null, []], [$found, $asked]);
}

// Dev mode gate
$_POST['url'] = $plg;
$GLOBALS['caSettings']['dev'] = 'no';
caFetchPluginCommits();
eq('refused without dev mode', ['ok' => false], $GLOBALS['returned']);
$GLOBALS['caSettings']['dev'] = 'yes';
caFetchPluginCommits();
eq('allowed in dev mode', [true, 'Dec 8, 2026'], [$GLOBALS['returned']['ok'], $GLOBALS['returned']['commits'][0]['date'] ?? null]);

// Release notes
$releases = 'https://github.com/f/app/releases.atom';
$answers = [$releases => $feed($entry('v1', '<p>'.str_repeat('A long enough note. ', 5).'</p>', 'https://github.com/f/app/releases/tag/v1'))];
[$found, $asked] = requestsFor(static fn() => caContainerReleases('f/app', 'https://github.com/f/app'));
eq('the project is enough, so the registry is not asked', [$releases], $asked);
eq('release title', 'v1', $found['releases'][0]['title'] ?? null);
[, $asked] = requestsFor(static fn() => caContainerReleases('f/app', 'https://github.com/f/app'));
eq('release notes are cached', [], $asked);
$GLOBALS['imageConfig'] = ['config' => ['Labels' => ['org.opencontainers.image.source' => 'https://github.com/f/app']]];
[$found, $asked] = requestsFor(static fn() => caContainerReleases('g/image', ''));
eq('without a project the image label is used', ['image registry-1.docker.io/g/image', $releases], $asked);
$GLOBALS['imageConfig'] = null;
[$found, $asked] = requestsFor(static fn() => caContainerReleases('h/none', ''));
eq('no release notes', [null, 1], [$found, count($asked)]);
[, $asked] = requestsFor(static fn() => caContainerReleases('h/none', ''));
eq('a failed registry lookup is not repeated', [], $asked);
$answers = ['https://github.com/i/private/releases.atom' => ['status' => 302, 'redirect' => 'https://github.com/login']];
[, $asked] = requestsFor(static fn() => caContainerReleases('i/private', 'https://github.com/i/private'));
ok('a redirect away from the feed is not followed', !in_array('https://github.com/login', $asked, true));

// Only the project of the image itself supplies its notes
foreach ([
	['vaultwarden/server:latest', 'dani-garcia/vaultwarden', true],
	['lscr.io/linuxserver/radarr', 'Radarr/Radarr', true],
	['ghcr.io/immich-app/immich-server:release', 'immich-app/immich', true],
	['postgres:17', 'postgres/postgres', true],
	['postgres:17', 'seiggy/lucia-dotnet', false],
	['redis:alpine', 'someone/redis-dashboard', false],
	['valkey/valkey', 'bdlnaredi/photos', false],
	['registry.example.com:5000/team/tool@sha256:abc', 'team/other', true],
] as [$image, $project, $expected]) eq("$project for $image", $expected, caProjectMatchesImage($image, explode('/', $project)));
$answers = ['https://github.com/seiggy/lucia-dotnet/releases.atom' => $answers[$releases] ?? $feed('')];
[$found, $asked] = requestsFor(static fn() => caContainerReleases('postgres:17', 'https://github.com/seiggy/lucia-dotnet'));
eq('an unrelated project is not asked', [null, ['image registry-1.docker.io/library/postgres:17']], [$found, $asked]);

// GitHub down: no registry request either, and cached
$answers = [];
[, $asked] = requestsFor(static fn() => caContainerReleases('j/app', 'https://github.com/j/app'));
eq('an outage does not use a registry request', ['https://github.com/j/app/releases.atom'], $asked);
[, $asked] = requestsFor(static fn() => caContainerReleases('j/app', 'https://github.com/j/app'));
eq('an outage is not asked for again', [], $asked);

// Merge commits of plain tags are not notes
$merge = 'Merge pull request #12 from a/some-branch with a longer commit subject line';
$answers = ['https://github.com/k/tags/releases.atom' => $feed($entry('v1', "<p>$merge</p>", 'https://github.com/k/tags/releases/tag/v1'))];
eq('a tag with only a merge commit has no notes', [], caGithubReleases('k', 'tags'));

// Pictures must still load from the cache
$uuid = '12345678-abcd-4bcd-8bcd-1234567890ab';
$answers = ['https://github.com/l/pics/releases.atom' => $feed($entry('v1', '<p>'.str_repeat('Long enough. ', 8).'</p><img src="https://private-user-images.githubusercontent.com/1/2-'.$uuid.'.png?jwt=secret.a-b_c&amp;x=1" width="9">', 'https://github.com/l/pics/releases/tag/v1'))];
caContainerReleases('l/pics', 'https://github.com/l/pics');
$stored = implode('', array_map('file_get_contents', glob($cacheDir.'/releases-*')));
ok('no expiring picture address is cached', strpos($stored, 'jwt=') === false);
ok('the permanent picture address is cached', strpos(stripslashes($stored), '<img src="https://github.com/user-attachments/assets/'.$uuid.'" width="9">') !== false);
suite_done();
