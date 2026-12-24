<?php
require_once __DIR__ . '/lib.php';

// Exercise the production bootstrap blocks without running Unraid services.
$root = dirname(__DIR__) . '/source/community.applications/usr/local/emhttp/plugins/community.applications/';
function sourceBetween($source, $start, $end) {
    $from = strpos($source, $start);
    if ($from === false) throw new RuntimeException('Missing start marker');
    $from += strlen($start);
    $to = strpos($source, $end, $from);
    if ($to === false) throw new RuntimeException('Missing end marker');
    return substr($source, $from, $to - $from);
}
$apps = file_get_contents($root . 'Apps.page');
$exec = file_get_contents($root . 'include/exec.php');
$blocks = [
    'Apps.page' => sourceBetween($apps, '$diagnosticsFile = htmlspecialchars(str_replace(\' \', \'_\', strtolower($var[\'NAME\'])));', '$firstRun ='),
    'exec.php' => sourceBetween($exec, '$caSettings[\'dynamixTheme\']  = $dynamixSettings[\'theme\'];', 'if ( ! is_file($caPaths[\'warningAccepted\']) )'),
];
$valid = [12, 24, 48, 96, '12', '24', '48', '96'];
$invalid = [null, '', 0, -1, 13, 25, 1000000, 'garbage', '24oops', '24.5', 24.5, true, false, [], ['24']];
foreach ($blocks as $name => $code) {
    foreach ($valid as $value) {
        $caSettings = ['maxPerPage' => $value];
        eval($code);
        eq($name . ' preserves ' . var_export($value, true), (int)$value, (int)$caSettings['maxPerPage']);
    }
    foreach ($invalid as $value) {
        $caSettings = ['maxPerPage' => $value];
        eval($code);
        eq($name . ' rejects ' . var_export($value, true), 12, $caSettings['maxPerPage']);
    }
    $caSettings = [];
    eval($code);
    eq($name . ' defaults missing setting', 12, $caSettings['maxPerPage']);
}
function getPost($key, $fallback) { return $GLOBALS['posted'] ?? $fallback; }
function write_ini_file($path, $settings) { $GLOBALS['saved'] = $settings; }
function postReturn($response) { $GLOBALS['response'] = $response; }
eval('function changeMaxPerPage() {' . sourceBetween($exec, 'function changeMaxPerPage() {', '################################################################'));
$caPaths = ['pluginSettings' => 'unused'];
foreach (array_merge($valid, $invalid) as $value) {
    $posted = $value;
    $saved = null;
    $caSettings = ['maxPerPage' => 48, 'unrelated' => 'keep'];
    changeMaxPerPage();
    $expected = in_array($value, $valid, true) ? (int)$value : 12;
    eq('save handler ' . var_export($value, true), $expected, (int)$caSettings['maxPerPage']);
    eq('save preserves other settings', 'keep', $caSettings['unrelated']);
}
suite_done();
