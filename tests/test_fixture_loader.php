<?php
/* Fixture-loader regression tests; no Unraid runtime or cache is required. */
require_once __DIR__ . "/lib.php";

function readJsonFile($path) {
	return json_decode(file_get_contents($path), true);
}

$fixture = tempnam(sys_get_temp_dir(), "ca-fixture-");
if ($fixture === false) throw new RuntimeException("Cannot create fixture");
try {
	$expected = [["Name" => "Example app"]];
	file_put_contents($fixture, json_encode($expected));
	$GLOBALS['caPaths'] = ['community-templates-info' => $fixture];
	unset($GLOBALS['templates']);
	ca_test_load_fixtures();
	eq("loads fixture using caPaths without CA_PATHS", $expected, $GLOBALS['templates']);

	$GLOBALS['templates'] = [["Name" => "Test override"]];
	ca_test_load_fixtures();
	eq("preserves supplied templates", [["Name" => "Test override"]], $GLOBALS['templates']);

	unset($GLOBALS['templates'], $GLOBALS['caPaths']);
	ca_test_load_fixtures();
	eq("missing path configuration leaves empty templates", [], $GLOBALS['templates']);

	$GLOBALS['caPaths'] = ['community-templates-info' => $fixture];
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
