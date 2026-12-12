<?php
/* Exercise the two createXML notice builders without the appliance bootstrap. */
require_once __DIR__ . '/lib.php';

$source = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/exec.php');
$rawLabel = '<img src=x onerror=alert(1)> & "quoted"';
$safeLabel = htmlspecialchars($rawLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

preg_match('/^\t\t\tforeach \(\$portChanges as \$c\) \{.*?^\t\t\t\}/ms', $source, $adjustLoop);
ok('adjustment notice builder exists', isset($adjustLoop[0]));
$portChanges = [['from' => 8080, 'to' => 8081, 'label' => $rawLabel]];
$lines = [];
eval($adjustLoop[0]);
eq('adjustment label is escaped', "<strong>$safeLabel</strong> port <strong>8080</strong> to <strong>8081</strong>", $lines[0] ?? null);

function findTemplatePortConflicts($template, $ports) { return $GLOBALS['noticeConflicts']; }
preg_match('/^\t\t\t\tforeach \( findTemplatePortConflicts\(\$storedTemplate, \$portsInUse\) as \$c \) \{.*?^\t\t\t\t\}/ms', $source, $reinstallLoop);
ok('reinstall notice builder exists', isset($reinstallLoop[0]));
$GLOBALS['noticeConflicts'] = [['port' => 8080, 'label' => $rawLabel]];
$storedTemplate = $portsInUse = [];
$lines = [];
eval($reinstallLoop[0]);
eq('reinstall label is escaped', "<strong>$safeLabel</strong> port <strong>8080</strong>", $lines[0] ?? null);

suite_done();
