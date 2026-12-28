<?php
// Run with: php tests/test_search_limit_override.php
require_once __DIR__ . '/chatty.php';
$source = file_get_contents(__DIR__ . '/../source/community.applications/usr/local/emhttp/plugins/community.applications/include/exec.php');
$start = strpos($source, "\nfunction get_content()");
$content = substr($source, $start, strpos($source, "\n}\n", $start) - $start);
$at = strpos($content, "\t\$limitOverride = ");
$end = $at === false ? false : strpos($content, "\n\t}\n", $at);

function check($condition, $message) {
	CATest::must($message, (bool)$condition);
}
check($end !== false, "get_content reads the override");
$block = substr($content, $at, $end + 4 - $at);

function getPost($name, $default) {
	return $GLOBALS['post'][$name] ?? $default;
}
foreach (["yes", "no"] as $setting) {
	foreach (["yes"=>"yes", "no"=>"no", ""=>$setting, "1"=>$setting] as $sent => $expected) {
		$GLOBALS['post'] = ['searchLimitOverride'=>(string)$sent];
		$GLOBALS['caSettings'] = ['searchLimitToName'=>$setting];
		eval($block);
		check($GLOBALS['caSettings']['searchLimitToName'] === $expected, "setting $setting with override '$sent' gives $expected");
	}
}

// Both of these save every setting, so the override must come after the last one.
$before = substr($content, 0, $at);
$after  = substr($content, $end);
check(strpos($before, "changeMax(") !== false, "the page size is saved first");
check( ! preg_match('/changeMax\(|write_ini_file\(/', $after), "the override is never saved as the setting");

echo "PASS: The search limit override applies to one request\n";
