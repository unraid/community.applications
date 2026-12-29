<?php
/* Plugin uninstall actions must keep feed names inside one JavaScript argument. */
require_once __DIR__ . "/lib.php";
require_once __DIR__ . "/load_functions.php";
caTestLoadFunctions("include/helpers.php", ["caSetPluginUpdate"]);

define("CA_PATHS", [
	"pluginTempDownload" => "/tmp/ca-uninstall-name-missing",
	"pluginPending" => "/tmp/ca-uninstall-name-pending/",
]);
function checkInstalledPlugin($template) { return true; }
function ca_plugin($field, $path) { return ["version" => "1.0", "launch" => $GLOBALS["launch"] ?? false][$field] ?? false; }

require_once dirname(__DIR__) . "/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin_helpers.php";

$name = "Bob's <Tool> & \"More\" );alert(1);//";
$template = [
	"Name" => $name,
	"Plugin" => true,
	"PluginURL" => "https://example.com/sample.plg",
	"pluginVersion" => "1.0",
	"UpdateAvailable" => false,
	"Language" => false,
	"NoInstall" => false,
	"pluginPending" => false,
];
$GLOBALS["caSettings"] = ["NoInstalls" => false];

$sidebar = caBuildActionsContext($template, [], [], false, null, "sample.plg");
[$cardTemplate, $card] = caProcessPluginTemplate($template);
$expectedName = json_encode($name, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
$expectedPath = json_encode("/var/log/plugins/sample.plg", JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
$expectedAction = "uninstallApp({$expectedPath},{$expectedName});";

foreach (["sidebar" => $sidebar, "card" => $card] as $source => $actions) {
	$uninstall = array_values(array_filter($actions, fn($action) => ($action["text"] ?? "") === "Uninstall"));
	eq("{$source} has one uninstall action", 1, count($uninstall));
	eq("{$source} quotes and escapes the full display name", $expectedAction, $uninstall[0]["action"] ?? null);
}

$pluginName = "x');alert(1);void('q.plg";
$template["PluginURL"] = "https://example.com/{$pluginName}";
$sidebar = caBuildActionsContext($template, [], [], false, null, $pluginName);
[$cardTemplate, $card] = caProcessPluginTemplate($template);
$expectedPath = json_encode("/var/log/plugins/{$pluginName}", JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
$expectedAction = "uninstallApp({$expectedPath},{$expectedName});";

foreach (["sidebar" => $sidebar, "card" => $card] as $source => $actions) {
	$uninstall = array_values(array_filter($actions, fn($action) => ($action["text"] ?? "") === "Uninstall"));
	eq("{$source} keeps a hostile plugin path inside one argument", $expectedAction, $uninstall[0]["action"] ?? null);
}

/* Community Applications and Tailscale are only uninstalled from the Plugins tab. The rest of their menu stays. */
$GLOBALS["launch"] = "Settings/Sample";
$menus = [
	"community.applications.plg" => ["Update", "Settings"],
	"tailscale.plg" => ["Update", "Settings"],
	"tailscale-preview.plg" => ["Update", "Settings"],
	"tailscale-extra.plg" => ["Update", "Settings", "Uninstall"],
];
foreach ($menus as $pluginName => $expected) {
	$template["PluginURL"] = "https://example.com/{$pluginName}";
	$template["pluginVersion"] = "2.0";
	$sidebar = caBuildActionsContext($template, [], [], false, null, $pluginName);
	[$cardTemplate, $card] = caProcessPluginTemplate($template);
	foreach (["sidebar" => $sidebar, "card" => $card] as $source => $actions) {
		eq("{$source} menu of {$pluginName}", $expected, array_column($actions, "text"));
	}
}

suite_done();
