<?php
require_once __DIR__.'/load_functions.php';
$dir = sys_get_temp_dir().'/ca-install-log-test-'.bin2hex(random_bytes(6));
mkdir($dir);
define('CA_PATHS', ['tempFiles' => $dir, 'installLog' => $dir.'/installLog.txt', 'registeredTabs' => $dir.'/missing-registry']);
caTestLoadFunctions('include/exec.php', ['saveInstallLog']);
function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
    echo "PASS: $message\n";
}
$file = "$dir/installLog.txt";
try {
    check(saveInstallLog("first\n<script>literal</script>"), 'Create log');
    check(saveInstallLog('second'), 'Append log');
    check(file_get_contents($file) === "first\n<script>literal</script>\nsecond\n", 'Preserve complete text and entry separators');
    $handle = fopen($file, 'c+b');
    ftruncate($handle, 20 * 1024 * 1024 - 5);
    fclose($handle);
    check(saveInstallLog('1234'), 'Append exactly to limit');
    clearstatcache(true, $file);
    check(filesize($file) === 20 * 1024 * 1024, 'Exact limit does not rotate');
    check(saveInstallLog('rotated'), 'Rotate over limit');
    check(file_get_contents($file) === "rotated\n", 'Rotation removes old content before append');
    check(!saveInstallLog([]), 'Reject non-string input');
    check(file_get_contents($file) === "rotated\n", 'Rejected input preserves log');
    unlink($file);
    mkdir($file);
    check(!saveInstallLog('failed'), 'Report unwritable log');
    rmdir($file);
} finally {
    if (is_file($file)) unlink($file);
    rmdir($dir);
}

// Exercise the production feed guard with a missing tab registration.
function postReturn($result) { $GLOBALS['guardResponse'] = $result; }
$source = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/exec.php');
$guardStart = strpos($source, 'if ( ! empty($_POST', 0);
$guardEnd = strpos($source, "switch (", $guardStart);
$guard = substr($source, $guardStart, $guardEnd - $guardStart);
foreach (['saveInstallLog', 'get_content'] as $action) {
    $_POST = ['action' => $action, 'caFeedCheck' => true, 'tabId' => 'expired-tab'];
    $GLOBALS['guardResponse'] = null;
    $reachedAction = (static function() use ($guard) {
        eval($guard);
        return $GLOBALS['guardResponse'] === null;
    })();
    check($reachedAction === ($action === 'saveInstallLog'), 'Feed guard permits only independent log save: '.$action);
}
