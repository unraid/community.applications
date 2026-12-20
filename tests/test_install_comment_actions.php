<?php
/* The app panel puts the comment prompt in front of installs only. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
caTestLoadFunctions('include/helpers.php', ['caJsArg']);
$skin = dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/';
$source = file_get_contents($skin.'skin.php');
$found = preg_match('/^\t\$installComments = array_values.*?^\t\}$/ms', $source, $match, PREG_OFFSET_CAPTURE);
eq('comment prompt exists', 1, $found);
function caTestActions(string $code, array $installComments): array {
	$actionsContext = [
		['icon'=>'ca_fa-install', 'action'=>'reinstallDocker("chat");'],
		['icon'=>'ca_fa-edit', 'action'=>'editSaved();', 'install'=>true],
		['icon'=>'ca_fa-edit', 'action'=>'editInstalled();'],
		['icon'=>'ca_fa-update', 'action'=>'update();'],
		['divider'=>true],
	];
	eval($code);
	return array_column($actionsContext, 'action');
}
if ($found) {
	[$code, $offset] = $match[0];
	eq('installs ask when there is a comment', ['caConfirmComments(["It\u0027s old"],function(){reinstallDocker("chat");});', 'caConfirmComments(["It\u0027s old"],function(){editSaved();});', 'editInstalled();', 'update();'], caTestActions($code, ['', "It's old"]));
	eq('nothing asks without a comment', ['reinstallDocker("chat");', 'editSaved();', 'editInstalled();', 'update();'], caTestActions($code, ['', '']));
	eq('the prompt is added before the buttons are built', true, $offset < strpos($source, '$installFirstAction = null;'));
	$decided = strpos($source, '$installComments = [$ModeratorComment, $CAComment];');
	eq('a language disclaimer alone does not ask', true, $decided !== false && $decided < strpos($source, '$ModeratorComment .= $disclaimLine1;'));
	eq('a deprecated language does ask', true, $decided > strpos($source, 'This application template has been deprecated'));
}
// Opening a saved template of an app that is not installed leads to an install.
preg_match_all('/^.*popupInstallXML\(.*\'user\'\);".*$/m', preg_replace('/^function caProcessDockerTemplate\(.*?^\}/ms', '', file_get_contents($skin.'skin_helpers.php')), $saved);
eq('saved templates are found', 2, count($saved[0]));
foreach ($saved[0] as $line) eq('saved template is marked as an install', true, str_contains($line, '"install"=>true'));
suite_done();
