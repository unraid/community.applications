<?php
/* Which Action Centre and Installed Apps cards get a checkbox, and whether it is for an update or for an uninstall. */

require_once __DIR__ . '/chatty.php';

function tr($text) {
	return $text;
}

function caHtml($text) {
	return htmlspecialchars((string)$text, ENT_QUOTES);
}

function arrayEntriesToObject($entries, $flag = true) {
	return array_fill_keys($entries, $flag);
}

require_once dirname(__DIR__) . "/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin_helpers.php";

function boxKind(array $template, string $type): string {
	$box = caRenderCheckbox($template + ['actionCentre' => true], "app", "App", $type);
	if ($box === "") return "none";
	return strpos($box, "data-uninstall='true'") !== false ? "uninstall" : "update";
}

$plugin = ['Plugin' => true, 'PluginURL' => 'https://example.com/sample.plg', 'Compatible' => true];

$cases = [
	['a deprecated container without an update', ['Deprecated' => true], 'docker', 'uninstall'],
	['a blacklisted container without an update', ['Blacklist' => true], 'docker', 'uninstall'],
	['a deprecated container with an update', ['Deprecated' => true, 'UpdateAvailable' => true], 'docker', 'update'],
	['a container whose update is gone, without a warning', ['UpdateAvailable' => false], 'docker', 'none'],
	['an incompatible plugin without an update', ['Compatible' => false] + $plugin, 'plugin', 'uninstall'],
	['a deprecated plugin without an update', ['Deprecated' => true] + $plugin, 'plugin', 'uninstall'],
	['a blacklisted plugin without an update', ['Blacklist' => true] + $plugin, 'plugin', 'uninstall'],
	['a deprecated plugin with an update', ['Deprecated' => true, 'UpdateAvailable' => true] + $plugin, 'plugin', 'update'],
	['a plugin whose update is gone, without a warning', $plugin, 'plugin', 'none'],
	['Community Applications itself', ['Compatible' => false, 'PluginURL' => 'https://example.com/community.applications.plg'] + $plugin, 'plugin', 'none'],
	['Tailscale', ['Compatible' => false, 'PluginURL' => 'https://example.com/tailscale.plg'] + $plugin, 'plugin', 'none'],
	['the Tailscale preview', ['Deprecated' => true, 'PluginURL' => 'https://example.com/tailscale-preview.plg'] + $plugin, 'plugin', 'none'],
	['Tailscale with an update', ['Deprecated' => true, 'UpdateAvailable' => true, 'PluginURL' => 'https://example.com/tailscale.plg'] + $plugin, 'plugin', 'update'],
	['a language pack', ['Language' => true, 'Deprecated' => true], 'language', 'none'],
];
foreach ($cases as [$what, $template, $type, $expected]) {
	$kind = boxKind($template, $type);
	CATest::must("$what: $expected", $kind === $expected, "got $kind");
}

$elsewhere = caRenderCheckbox(['Deprecated' => true, 'Installed' => true], "app", "App", "docker");
CATest::must('a deprecated app outside the Action Centre gets no checkbox', $elsewhere === "", $elsewhere);

/* Installed Apps: a card has a checkbox when its own menu can uninstall it. */
function installedBox(array $template, string $type, string ...$actions): string {
	$context = array_map(function($action) { return ['text' => 'Any language', 'action' => $action]; }, $actions);
	return caRenderCheckbox($template + ['Uninstall' => true, 'actionsContext' => array_merge([['divider' => true]], $context)], "app", "App", $type);
}
$language = ['Language' => true, 'LanguagePack' => 'nl_NL'];
$installed = [
	['an installed container', [], 'docker', ["updateDocker('app');", "uninstallDocker('app','App');"], true],
	['an installed container with an update', ['UpdateAvailable' => true], 'docker', ["uninstallDocker('app','App');"], true],
	['an installed plugin', $plugin, 'plugin', ['uninstallApp("/var/log/plugins/sample.plg","App");'], true],
	['an installed language pack', $language, 'language', ["CAswitchLanguage('nl_NL');", "removeLanguage('nl_NL');"], true],
	['the language pack in use', $language, 'language', ["updateLanguage('nl_NL');"], false],
	['Community Applications in Installed Apps', $plugin, 'plugin', ["openNewWindow('/Apps/Settings');"], false],
	['a plugin with an operation that still runs', $plugin, 'plugin', [], false],
];
foreach ($installed as [$what, $template, $type, $actions, $expected]) {
	$box = installedBox($template, $type, ...$actions);
	CATest::must("$what: ".($expected ? "uninstall" : "none"), (strpos($box, "data-uninstall='true'") !== false) === $expected && ($expected || $box === ""), $box);
}
$box = installedBox($language, 'language', "removeLanguage('nl_NL');");
CATest::must('a language pack is selected by its code', strpos($box, "data-name='nl_NL'") !== false, $box);
$state = $language + ['Uninstall' => true, 'actionsContext' => [['action' => "removeLanguage('nl_NL');"]]];
CATest::must('a redrawn language pack keeps its uninstall tick', caCheckedState($state, 'Dutch', [], ['uninstallLanguage' => ['nl_NL']]) === "checked", "not ticked");
CATest::must('an app that is not installed gets no uninstall checkbox', installedBox(['Uninstall' => false], 'docker', "uninstallDocker('app','App');") === "", "checkbox");

[$selected, $updates] = caNormalizeSelectedApps(['docker' => ['web'], 'plugin' => [], 'uninstallDocker' => ['old'], 'uninstallPlugin' => ['https://example.com/old.plg']]);
$container = ['actionCentre' => true, 'Deprecated' => true];
$oldPlugin = ['actionCentre' => true, 'Deprecated' => true] + $plugin;
CATest::must('a redrawn container keeps its uninstall tick', caCheckedState($container, 'old', $updates, $selected) === "checked", "not ticked");
CATest::must('a redrawn plugin keeps its uninstall tick', caCheckedState($oldPlugin, 'https://example.com/old.plg', $updates, $selected) === "checked", "not ticked");
CATest::must('an update tick does not become an uninstall tick when the update is gone', caCheckedState($container, 'web', $updates, $selected) === "", "ticked");
CATest::must('an uninstall tick does not become an update tick', caCheckedState($container + ['UpdateAvailable' => true], 'old', $updates, $selected) === "", "ticked");
CATest::must('a redrawn card keeps its update tick', caCheckedState($container + ['UpdateAvailable' => true], 'web', $updates, $selected) === "checked", "not ticked");
[$selected, $updates] = caNormalizeSelectedApps(null);
CATest::must('no selection ticks nothing', caCheckedState($container, 'old', $updates, $selected) === "", "ticked");

echo "Uninstall checkbox tests passed\n";
