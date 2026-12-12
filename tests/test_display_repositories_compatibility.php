<?php
require_once __DIR__ . '/lib.php';

$root = dirname(__DIR__) . '/source/community.applications/usr/local/emhttp/plugins/community.applications/';
$source = file_get_contents($root . 'include/exec.php');
$start = strpos($source, 'function displayRepositories() {');
$end = strpos($source, "\n######################################################################################", $start);
if ($start === false || $end === false) throw new RuntimeException('displayRepositories source not found');

function getGlobals() {}
function readJsonFile($path) {
    return $path === 'repositories' ? $GLOBALS['repositoryFixtures'] : ['community' => $GLOBALS['templateFixtures']];
}
function writeJsonFile($path, $data) { $GLOBALS['displayedRepositories'] = $data['community']; }
function addMissingVars($value) { return $value; }
function mySort($a, $b) { return strcmp($a['RepoName'], $b['RepoName']); }
function versionCheck($template) {
    return !isset($template['MinVer']) || version_compare($template['MinVer'], $GLOBALS['caSettings']['unRaidVersion']) <= 0;
}
eval(substr($source, $start, $end - $start));
$start = strpos($source, 'function get_content() {');
$end = strpos($source, "\n########################################################", $start);
if ($start === false || $end === false) throw new RuntimeException('get_content source not found');
function getPost($key, $fallback) { return $GLOBALS['posted'][$key] ?? $fallback; }
function display_apps($page, $selected, $startup) {
    return 'repositories:' . implode(',', array_column($GLOBALS['displayedRepositories'], 'RepoName'));
}
function postReturn($response) { $GLOBALS['responses'][] = $response; }
eval(substr($source, $start, $end - $start));

$warnings = [];
set_error_handler(function($severity, $message) use (&$warnings) {
    if (error_reporting() & $severity) $warnings[] = $message;
});
$caPaths = ['repositoryList' => 'repositories', 'community-templates-allSearchResults' => 'templates',
    'community-templates-displayed' => 'templates', 'startupDisplayed' => 'absent',
    'repositoriesDisplayed' => 'output'];
$repositoryFixtures = [
    'Ready' => ['bio' => ''], 'TooNew' => ['bio' => ''], 'ExplicitlyBlocked' => ['bio' => ''],
];
$templateFixtures = [
    ['RepoName' => 'Ready', 'Blacklist' => false, 'Deprecated' => false],
    ['RepoName' => 'TooNew', 'Blacklist' => false, 'Deprecated' => false, 'MinVer' => '8.0.0'],
    ['RepoName' => 'ExplicitlyBlocked', 'Blacklist' => false, 'Deprecated' => false, 'Compatible' => false],
];
$caSettings = ['hideIncompatible' => 'true', 'hideDeprecated' => 'true', 'unRaidVersion' => '7.0.0', 'favourite' => ''];
displayRepositories();
eq('missing compatibility produces no PHP warnings', [], $warnings);
eq('missing compatibility is calculated when hiding incompatible apps', ['Ready'],
    array_column($displayedRepositories, 'RepoName'));

$caSettings['hideIncompatible'] = 'false';
displayRepositories();
eq('all repositories remain visible when incompatible apps are shown',
    ['ExplicitlyBlocked', 'Ready', 'TooNew'], array_column($displayedRepositories, 'RepoName'));

$caSettings['hideIncompatible'] = 'true';
$posted = ['category' => 'repos'];
$responses = [];
get_content();
eq('repository action sends exactly one response', 1, count($responses));
eq('repository action returns repository cards',
    "<div class='ca_templatesDisplay'>repositories:Ready</div>", $responses[0]['display'] ?? null);

$startupFlag = tempnam(sys_get_temp_dir(), 'ca-startup-');
$caPaths['startupDisplayed'] = $startupFlag;
$repositoryFixtures['0x1917/3U'] = ['bio' => ''];
$GLOBALS['templates'] = [
    ['RepoName' => '0x1917/3U', 'Blacklist' => false, 'Deprecated' => false],
];
$responses = [];
get_content();
eq('home to repositories sends one response', 1, count($responses));
eq('home to repositories renders the slash named repository',
    "<div class='ca_templatesDisplay'>repositories:0x1917/3U</div>", $responses[0]['display'] ?? null);
eq('home marker is removed after repository selection', false, is_file($startupFlag));
if (is_file($startupFlag)) unlink($startupFlag);
restore_error_handler();

$start = strpos($source, 'function getRepoDescription() {');
$end = strpos($source, "\n###########################################", $start);
if ($start === false || $end === false) throw new RuntimeException('getRepoDescription source not found');
function getRepoDescriptionSkin($repository) { return ['repository' => $repository]; }
eval(substr($source, $start, $end - $start));
$posted = ['repository' => 'A &amp; B Repository'];
$responses = [];
getRepoDescription();
eq('popup endpoint preserves literal entity text in repository names',
    'A &amp; B Repository', $responses[0]['repository'] ?? null);

$skin = file_get_contents($root . 'skins/Narrow/skin.php');
if (!preg_match('/\$ID = (?:str_replace\(" ","",\$RepoName\)|bin2hex\(\$RepoName\));/', $skin, $match)) {
    throw new RuntimeException('repository card ID generation not found');
}
$RepoName = '0x1917/3U';
eval($match[0]);
ok('repository card ID contains only selector safe characters', ctype_alnum($ID));
$firstId = $ID;
$otherRepoName = '0x19173U';
$RepoName = $otherRepoName;
eval($match[0]);
eq('repository card IDs preserve punctuation differences', false, $ID === $firstId);

$start = strpos($skin, 'if ( $count == 1 && ! isset($template[\'homeScreen\']) && $pageNumber == 1 ) {');
$end = strpos($skin, '  // Handle MaxPerPage', $start);
if ($start === false || $end === false) throw new RuntimeException('single repository popup source not found');
$count = 1;
$pageNumber = 1;
foreach (["Bob's Repository", 'Bobs & Sons Repository', '</script> Repository'] as $name) {
    $template = ['RepositoryTemplate' => true, 'RepoName' => $name];
    $displayHeader = '';
    eval(substr($skin, $start, $end - $start));
    preg_match('~<script>showRepoPopup\\((.*)\\);</script>~', $displayHeader, $popup);
    eq('single repository popup keeps the exact name', $name, json_decode($popup[1] ?? 'null'));
    eq('single repository popup emits one script tag', 1, substr_count($displayHeader, '</script>'));
}
suite_done();
