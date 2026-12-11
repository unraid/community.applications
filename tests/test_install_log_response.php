<?php
require_once __DIR__.'/load_functions.php';
$log = tempnam(sys_get_temp_dir(), 'ca-log-response-');
unlink($log);
define('CA_PATHS', ['installLog' => $log]);
function debug($message) {}
caTestLoadFunctions('include/helpers.php', ['postReturn']);
caTestLoadFunctions('include/exec.php', ['saveInstallLog']);
function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
$source = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/exec.php');
$start = strpos($source, "case 'checkInstallLog':");
check($start !== false, 'Dedicated page-load log check exists');
$end = strpos($source, "case 'registerTab':", $start);
$dispatch = 'switch ($_POST["action"]) {'.substr($source, $start, $end - $start).'}';
function requestLog($action, $contents = null) {
    global $dispatch;
    $_POST = ['action' => $action, 'contents' => $contents];
    eval($dispatch);
    return json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
}
try {
    $result = requestLog('checkInstallLog');
    check($result['script'] === "$('.caInstallLogs').toggleClass('ca_hide',true);", 'Startup hides button without log');
    $result = requestLog('saveInstallLog', 'completed output');
    check($result['saved'] === true, 'Save succeeds');
    check($result['script'] === "$('.caInstallLogs').removeClass('ca_hide');", 'Save reply shows button');
    $result = requestLog('checkInstallLog');
    check($result['script'] === "$('.caInstallLogs').toggleClass('ca_hide',false);", 'Startup shows existing log');
    $result = requestLog('saveInstallLog', []);
    check($result['saved'] === false && $result['script'] === '', 'Failed save does not show button');
    foreach ([[], ['Tools', 'Media'], ['saved' => true], ['script' => 'existingAction()']] as $payload) {
        $_POST = ['action' => 'unrelated'];
        postReturn($payload);
        check(json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR) === $payload, 'Ordinary replies remain unchanged');
    }
    $GLOBALS['script'] = 'existingGlobal();';
    postReturn(['script' => 'existingAction()']);
    $result = json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
    check($result === ['script' => 'existingAction()', 'globalScript' => 'existingGlobal();'], 'Preserve existing script handling');
} finally {
    if (is_file($log)) unlink($log);
}
echo "PASS: startup check and save control visibility; shared postReturn has no log handling\n";
