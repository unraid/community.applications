<?php
require_once __DIR__.'/load_functions.php';
$dir = sys_get_temp_dir().'/ca-install-log-test-'.bin2hex(random_bytes(6));
mkdir($dir);
define('CA_PATHS', ['tempFiles' => $dir, 'installLog' => $dir.'/installLog.txt']);
caTestLoadFunctions('include/exec.php', ['saveInstallLog']);
function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
    echo "PASS: $message\n";
}
$file = "$dir/installLog.txt";
try {
    check(saveInstallLog("first\n<script>literal</script>"), 'Create log');
    check(saveInstallLog('second'), 'Append log');
    check(file_get_contents($file) === "<hr>\nfirst\n<script>literal</script>\n<hr>\nsecond\n", 'Preserve complete text and entry separators');
    $handle = fopen($file, 'c+b');
    ftruncate($handle, 20 * 1024 * 1024 - 10);
    fclose($handle);
    check(saveInstallLog('1234'), 'Append exactly to limit');
    clearstatcache(true, $file);
    check(filesize($file) === 20 * 1024 * 1024, 'Exact limit does not rotate');
    check(saveInstallLog('rotated'), 'Rotate over limit');
    check(file_get_contents($file) === "<hr>\nrotated\n", 'Rotation removes old content before append');
    check(!saveInstallLog([]), 'Reject non-string input');
    check(file_get_contents($file) === "<hr>\nrotated\n", 'Rejected input preserves log');
    unlink($file);
    mkdir($file);
    check(!saveInstallLog('failed'), 'Report unwritable log');
    rmdir($file);
} finally {
    if (is_file($file)) unlink($file);
    rmdir($dir);
}
