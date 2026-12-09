<?php
/* Next's fixture loader must use CA_PATHS, not beta's older global map. */
require_once __DIR__ . "/lib.php";

function readJsonFile($path) {
	return json_decode(file_get_contents($path), true);
}

unset($GLOBALS['templates']);
ca_test_load_fixtures();
eq("missing CA_PATHS leaves empty templates", [], $GLOBALS['templates']);

$fixture = tempnam(sys_get_temp_dir(), "ca-fixture-");
if ($fixture === false) throw new RuntimeException("Cannot create fixture");
try {
	$expected = [["Name" => "Example app"]];
	file_put_contents($fixture, json_encode($expected));
	define("CA_PATHS", ['community-templates-info' => $fixture]);
	unset($GLOBALS['templates'], $GLOBALS['caPaths']);
	ca_test_load_fixtures();
	eq("loads fixture using CA_PATHS without caPaths", $expected, $GLOBALS['templates']);

	$GLOBALS['caPaths'] = ['community-templates-info' => $fixture . ".missing"];
	unset($GLOBALS['templates']);
	ca_test_load_fixtures();
	eq("ignores the obsolete global path map", $expected, $GLOBALS['templates']);

	$GLOBALS['templates'] = [["Name" => "Test override"]];
	ca_test_load_fixtures();
	eq("preserves supplied templates", [["Name" => "Test override"]], $GLOBALS['templates']);

	file_put_contents($fixture, '"not an array"');
	unset($GLOBALS['templates']);
	ca_test_load_fixtures();
	eq("ignores non-array fixture", [], $GLOBALS['templates']);

	unlink($fixture);
	unset($GLOBALS['templates']);
	ca_test_load_fixtures();
	eq("missing fixture leaves empty templates", [], $GLOBALS['templates']);
} finally {
	if (is_file($fixture)) unlink($fixture);
}
suite_done();
