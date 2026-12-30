<?php
/* The app popup keeps Uninstall / Remove at the far left and the main action,
   Install or Update, at the far right. */
require_once __DIR__.'/lib.php';
$GLOBALS['skin'] = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin.php');
define('CA_PATHS', ['community-templates-info-full'=>__FILE__]);
require_once __DIR__.'/load_functions.php';
caTestLoadFunctions('skins/Narrow/skin.php', ['caNormalizePopupActions', 'caCompactPopupActionContext']);

$start = strpos($skin, "\t\$installFamilyTexts = [");
$end = strpos($skin, "\tob_start();", (int)$start);
$rowStart = strpos($skin, "<div class='popupStickyActions'>");
$rowEnd = strpos($skin, "<?= \$liveStatsBlock ?>", (int)$rowStart);
if ($start === false || $end === false || $rowStart === false || $rowEnd === false) {
	throw new RuntimeException('Missing the action buttons in displayPopup');
}
$GLOBALS['groups'] = substr($skin, $start, $end - $start);
$GLOBALS['row'] = substr($skin, $rowStart, $rowEnd - $rowStart);

/* The buttons from left to right, each with the class that gives it its color.
   Takes the text and icon of each action, as caBuildActionsContext() and
   caBuildLanguageActions() list them. */
function popupButtons(array $icons): array {
	$actions = [];
	foreach ($icons as $label => $icon) $actions[] = ['icon'=>"ca_fa-$icon", 'text'=>$label, 'action'=>'run();'];
	[$actionsButtonItems, $popupShortcut, $popupUninstallAction] = caNormalizePopupActions($actions);
	$readmeButton = '';
	$installFirstAction = null;
	eval($GLOBALS['groups']);
	ob_start();
	eval('?>'.$GLOBALS['row']);
	preg_match_all("~<div class='caButton actionsPopup ?(actions\w+)?[^']*'><span[^>]*>([^<]*)</span>~", ob_get_clean(), $found, PREG_SET_ORDER);
	return array_map(static function($button) { return trim("{$button[2]} {$button[1]}"); }, $found);
}

eq('a plugin with an update has Uninstall first and Update last', ['Uninstall actionsUninstall', 'Settings', 'Update actionsUpdate'], popupButtons(['Update'=>'update', 'Settings'=>'pluginSettings', 'Uninstall'=>'delete']));
eq('a container keeps its other buttons between them', ['Uninstall actionsUninstall', 'WebUI', 'Edit', 'Update actionsUpdate'], popupButtons(['WebUI'=>'globe', 'Update'=>'update', 'Edit'=>'edit', 'Uninstall'=>'delete']));
eq('an update replaces Install second', ['Uninstall actionsUninstall', 'Update actionsUpdate'], popupButtons(['Update'=>'update', 'Install second'=>'install', 'Uninstall'=>'delete']));
eq('a plugin without an update has Uninstall first', ['Uninstall actionsUninstall', 'Settings'], popupButtons(['Settings'=>'pluginSettings', 'Uninstall'=>'delete']));
eq('a language pack names its update in its own language', ['Uninstall actionsUninstall', 'Auf Deutsch umschalten', 'Sprachpaket aktualisieren actionsUpdate'], popupButtons(['Auf Deutsch umschalten'=>'switchto', 'Sprachpaket aktualisieren'=>'update', 'Uninstall'=>'delete']));
eq('the language in use has only its update', ['Update Language Pack actionsUpdate'], popupButtons(['Update Language Pack'=>'update']));
eq('a previous container has Remove first and Reinstall last', ['Remove actionsUninstall', 'Edit', 'Default Install', 'Reinstall actionsInstall'], popupButtons(['Reinstall'=>'install', 'Edit'=>'edit', 'Default Install'=>'install', 'Remove'=>'delete']));
eq('a previous plugin has Remove first and Reinstall last', ['Remove actionsUninstall', 'Reinstall actionsInstall'], popupButtons(['Reinstall'=>'install', 'Remove'=>'delete']));
eq('an app that is not installed only has Install', ['Install actionsInstall'], popupButtons(['Install'=>'install']));
suite_done();
