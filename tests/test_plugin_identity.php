<?php
/* Regression tests for CA plugin URL identity matching. */

require_once dirname(__DIR__) . "/source/community.applications/usr/local/emhttp/plugins/community.applications/include/plugin_identity.php";

$failures = 0;

function expectPluginIdentity(string $label, bool $expected, string $installedUrl, string $templateUrl): void {
	global $failures;
	$actual = caPluginUrlMatchesTemplate($installedUrl, $templateUrl);
	if ($actual !== $expected) {
		$failures++;
		fwrite(STDERR, "FAIL: {$label}: expected " . ($expected ? "true" : "false") . ", got " . ($actual ? "true" : "false") . "\n");
		return;
	}
	echo "PASS: {$label}\n";
}

$canonicalCa = "https://raw.githubusercontent.com/unraid/community.applications/master/plugins/community.applications.plg";
$canonicalOther = "https://raw.githubusercontent.com/example/other/master/other.plg";
$preview = "https://raw.githubusercontent.com/unraid/community.applications/pr-previews/pr/127/community.applications.plg";

expectPluginIdentity("canonical URL", true, $canonicalCa, $canonicalCa);
expectPluginIdentity("normalization", true, "  " . strtoupper($canonicalCa) . "  ", $canonicalCa);
expectPluginIdentity("official CA PR preview", true, $preview, $canonicalCa);
expectPluginIdentity("preview is not another plugin", false, $preview, $canonicalOther);
expectPluginIdentity("fork preview rejected", false, str_replace("/unraid/", "/someone/", $preview), $canonicalCa);
expectPluginIdentity("non-numeric PR rejected", false, str_replace("/127/", "/abc/", $preview), $canonicalCa);
expectPluginIdentity("wrong preview branch rejected", false, str_replace("/pr-previews/", "/beta/", $preview), $canonicalCa);
expectPluginIdentity("wrong manifest rejected", false, str_replace("community.applications.plg", "other.plg", $preview), $canonicalCa);

$next = "https://raw.githubusercontent.com/unraid/community.applications/next/plugins/community.applications.plg";
expectPluginIdentity("official CA next", true, $next, $canonicalCa);
expectPluginIdentity("next is not another plugin", false, $next, $canonicalOther);
expectPluginIdentity("fork next rejected", false, str_replace("/unraid/", "/someone/", $next), $canonicalCa);
expectPluginIdentity("wrong next manifest rejected", false, str_replace("community.applications.plg", "other.plg", $next), $canonicalCa);

$nextFilename = str_replace("community.applications.plg", "community.applications-next.plg", $next);
expectPluginIdentity("official next filename", true, $nextFilename, $canonicalCa);
expectPluginIdentity("fork next filename rejected", false, str_replace("/unraid/", "/someone/", $nextFilename), $canonicalCa);
$registration = sys_get_temp_dir() . "/ca-registration-" . bin2hex(random_bytes(8));
mkdir($registration);
if (caInstalledPluginFile($registration) !== "$registration/community.applications.plg") $failures++;
touch("$registration/community.applications-next.plg");
if (caInstalledPluginFile($registration) !== "$registration/community.applications-next.plg") $failures++;
unlink("$registration/community.applications-next.plg");
rmdir($registration);

if ($failures > 0) {
	fwrite(STDERR, "{$failures} plugin identity test(s) failed\n");
	exit(1);
}

echo "All plugin identity tests passed\n";
