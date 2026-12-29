<?php
namespace PreviousAppsModeratorCommentTest;
/* When the feed's top-level "deprecated" or "blacklisted" map lists an image,
   CA flags the app and shows the moderator's comment. The action centre and the
   app popup used the wrong lookup for the deprecated comment, so it was blank or "1". */
require_once __DIR__ . "/lib.php";

// Any PHP warning, such as "Undefined array key", fails the test. Calls the code
// silences with @ are still ignored.
set_error_handler(function ($number, $message) {
    if (error_reporting() & $number) throw new \ErrorException($message);
    return true;
});

$root = dirname(__DIR__) . '/source/community.applications/usr/local/emhttp/plugins/community.applications/';
function loadFunction($file, $name, $nextMarker) {
    $source = file_get_contents($file);
    $start = strpos($source, 'function ' . $name . '(');
    $end = strpos($source, $nextMarker, $start);
    if ($start === false || $end === false) throw new \RuntimeException('Function not found');
    eval('namespace ' . __NAMESPACE__ . '; ' . substr($source, $start, $end - $start));
}
function getGlobals() {}
function getPost($key, $fallback) { return $GLOBALS['post'][$key] ?? $fallback; }
function getAllInfo() { return $GLOBALS['installedContainers']; }
function readJsonFile($file) { return is_file($file) ? json_decode(file_get_contents($file), true) : []; }
function writeJsonFile($file, $value) { file_put_contents($file, json_encode($value)); }
function readXmlFile($file) { return $GLOBALS['userTemplates'][basename($file)] ?? false; }
function fixDescription($text) { return $text; }
function startsWith($haystack, $needle) { return $needle !== '' && strpos($haystack, $needle) === 0; }
function searchArray($rows, $key, $value) { foreach ($rows as $i => $row) if (($row[$key] ?? null) === $value) return $i; return false; }
function postReturn($result) {}
// usort() resolves the string callback "mySort" in the global namespace.
eval('function mySort($a, $b) { return strcmp($a["Name"], $b["Name"]); }');
loadFunction($root . 'include/exec.php', 'previous_apps', 'function remove_application(');

$dir = sys_get_temp_dir() . '/ca-previous-apps-' . getmypid();
@mkdir("$dir/templates-user", 0777, true);
$caPaths = [
    'extraBlacklist' => "$dir/extraBlacklist.json",
    'extraDeprecated' => "$dir/extraDeprecated.json",
    'dockerUpdateStatus' => "$dir/dockerUpdateStatus.json",
    'dockerManTemplates' => "$dir/templates-user",
    'community-templates-displayed' => "$dir/displayed.json",
    'community-templates-allSearchResults' => "$dir/all.json",
    'community-templates-catSearchResults' => "$dir/cat.json",
    'repositoriesDisplayed' => "$dir/repos.json",
    'startupDisplayed' => "$dir/startup.json",
    'dockerSearchActive' => "$dir/search.json",
];
$caSettings = ['dockerRunning' => true];
$GLOBALS['templates'] = []; // The app is no longer in the feed's applist.
$post = ['installed' => 'action', 'filter' => 'docker']; // The action centre list.

/** Run previous_apps() for one installed container that is no longer in the feed. */
function actionCentreItem($repository, $blacklist, $deprecated) {
    global $caPaths;
    $GLOBALS['installedContainers'] = [['Name' => 'removed-app', 'Image' => $repository]];
    $GLOBALS['userTemplates'] = ['my-removed-app.xml' => [
        'Name' => 'removed-app', 'Repository' => $repository, 'Overview' => 'Old app',
        'Blacklist' => false, 'Deprecated' => false,
    ]];
    touch($caPaths['dockerManTemplates'] . '/my-removed-app.xml');
    writeJsonFile($caPaths['extraBlacklist'], $blacklist);
    writeJsonFile($caPaths['extraDeprecated'], $deprecated);
    previous_apps();
    return readJsonFile($caPaths['community-templates-displayed'])['community'][0] ?? [];
}

$comment = 'Use the linuxserver foldingathome app instead.';
try {
    $app = actionCentreItem('mobiusnine/foldingathome', [], ['mobiusnine/foldingathome' => $comment]);
    eq('action centre: a deprecated removed app is flagged as deprecated', true, $app['Deprecated'] ?? null);
    eq('action centre: a deprecated removed app shows the moderator comment', $comment, $app['ModeratorComment'] ?? null);

    $app = actionCentreItem('someone/bad-image', ['someone/bad-image' => 'This image is unsafe.'], []);
    eq('action centre: a blacklisted removed app is flagged as blacklisted', true, $app['Blacklist'] ?? null);
    eq('action centre: a blacklisted removed app shows the moderator comment', 'This image is unsafe.', $app['ModeratorComment'] ?? null);
} finally {
    array_map('unlink', glob("$dir/templates-user/*") ?: []);
    array_map('unlink', glob("$dir/*.json") ?: []);
    @rmdir("$dir/templates-user");
    @rmdir($dir);
}

// skin.php repeats the deprecated lookup for the card list and the popup. Run each copy.
$skin = file_get_contents($root . 'skins/Narrow/skin.php');
$marker = "if ( ! \$template['Deprecated'] && isset(\$extraDeprecated[\$template['Repository']]) ) {";
$copies = 0;
for ($at = strpos($skin, $marker); $at !== false; $at = strpos($skin, $marker, $at + 1)) {
    $block = substr($skin, $at, strpos($skin, '}', $at) - $at + 1);
    $template = ['Deprecated' => false, 'Repository' => 'mobiusnine/foldingathome'];
    $extraDeprecated = ['mobiusnine/foldingathome' => $comment];
    eval($block);
    $line = substr_count(substr($skin, 0, $at), "\n") + 1;
    eq("skin.php line $line: the deprecated app shows the moderator comment", $comment, $template['ModeratorComment'] ?? null);
    $copies++;
}
eq('skin.php has the card list and popup copies of the deprecated lookup', 2, $copies);

suite_done();
