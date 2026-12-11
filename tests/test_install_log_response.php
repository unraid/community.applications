<?php
require_once __DIR__.'/load_functions.php';
$log = tempnam(sys_get_temp_dir(), 'ca-log-response-');
define('CA_PATHS', ['installLog' => $log]);
function debug($message) {}
caTestLoadFunctions('include/helpers.php', ['postReturn']);
$_POST = ['action' => 'test'];
function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
try {
    $GLOBALS['script'] = 'existingGlobal();';
    foreach ([true, false, true] as $exists) {
        if ($exists) touch($log); else unlink($log);
        postReturn(['script' => 'existingAction()', 'saved' => true]);
        $result = json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        $hide = $exists ? 'false' : 'true';
        check($result['script'] === "existingAction();$('.caInstallLogs').toggleClass('ca_hide',$hide);", 'Append visibility call without losing action script');
        check($result['globalScript'] === 'existingGlobal();', 'Preserve global script');
        check($result['saved'] === true, 'Preserve callback payload');
        check(!array_key_exists('installLogExists', $result), 'No redundant visibility response field');
    }
	unset($GLOBALS['script']);
	foreach ([[], ['Tools', 'Media']] as $list) {
		postReturn($list);
		check(json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR) === $list, 'Preserve JSON list responses');
	}
} finally {
    if (is_file($log)) unlink($log);
}
echo "PASS: postReturn controls log visibility via existing script and preserves response fields\n";
