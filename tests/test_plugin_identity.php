<?php
/* Regression tests for CA plugin URL identity matching. */

require_once __DIR__ . "/chatty.php";
require_once dirname(__DIR__) . "/source/community.applications/usr/local/emhttp/plugins/community.applications/include/plugin_identity.php";

function expectPluginIdentity(string $label, bool $expected, string $installedUrl, string $templateUrl): void {
	CATest::eq($label, $expected, caPluginUrlMatchesTemplate($installedUrl, $templateUrl));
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
expectPluginIdentity("official CA next matches itself", true, $next, $next);
expectPluginIdentity("installed next is not stable CA", false, $next, $canonicalCa);
expectPluginIdentity("installed stable CA is not next", false, $canonicalCa, $next);
expectPluginIdentity("preview does not also match next", false, $preview, $next);
expectPluginIdentity("same filename at a different URL", false, "https://example.com/other.plg", $canonicalOther);
expectPluginIdentity("next is not another plugin", false, $next, $canonicalOther);
expectPluginIdentity("fork next rejected", false, str_replace("/unraid/", "/someone/", $next), $canonicalCa);
expectPluginIdentity("wrong next manifest rejected", false, str_replace("community.applications.plg", "other.plg", $next), $canonicalCa);

exit(CATest::summary());
