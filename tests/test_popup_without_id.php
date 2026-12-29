<?php
/* A previous app that is no longer in the feed has no ID. Its sidebar must render
   without a PHP warning. */
require_once __DIR__.'/lib.php';
set_error_handler(function($level, $message) { throw new ErrorException($message); });
function tr($text, $options = -1) { return $text; }
$source = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin.php');
if (!preg_match('/^\tif \(! \$Plugin && ! \$Language\) \{\n\t\t\$lastUpdateMsg.*?^\t\}/ms', $source, $lastUpdate)) {
	throw new RuntimeException('Missing last update row in displayPopup');
}
function lastUpdateRow(array $template): string {
	$Plugin = $Language = false;
	$LastUpdate = null;
	$detailsRows = [];
	eval($GLOBALS['lastUpdate'][0]);
	return implode("", $detailsRows);
}
$row = "<tr><td class='popupTableLeft'>Last Update:</td><td class='popupTableRight'>%s</td></tr>";
eq('no ID shows plain text', sprintf($row, 'Unknown'), lastUpdateRow([]));
eq('false means no ID', sprintf($row, 'Unknown'), lastUpdateRow(['ID'=>false]));
eq('an ID keeps the element that the lookup fills in', sprintf($row, "<span id='template0'>Unknown <span class='ca_note'><span class='ca_fa-asterisk'></span></span></span>"), lastUpdateRow(['ID'=>0]));

// The rows that Previous Apps passes to the sidebar
function readXmlFile($file) { return ['Name'=>basename($file), 'Repository'=>"acme/".basename($file), 'Overview'=>'Text']; }
function fixDescription($text) { return $text; }
function searchArray() { return false; }
require_once dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/previous_apps_helpers.php';
$rows = (new ReflectionMethod('PreviousAppsHelpers', 'collectLegacyDockerApplications'))->invoke(null, ['/boot/gone', '/boot/listed'], [], [['Name'=>'listed', 'Repository'=>'acme/listed:latest', 'ID'=>0]], [], []);
eq('only an app in the feed has an ID', [false, 0], array_column($rows, 'ID'));
suite_done();
