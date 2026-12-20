<?php
/* The app panel puts the comment prompt in front of installs only. */
require_once __DIR__.'/lib.php';
$source = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin.php');
$found = preg_match('/^\tif \(empty\(\$Language\) && \(\$ModeratorCommentBlock.*?^\t\}$/ms', $source, $match);
eq('comment prompt exists', 1, $found);
function caTestActions(string $code, $Language, string $ModeratorCommentBlock, string $CACommentBlock): array {
	$actionsContext = [
		['icon'=>'ca_fa-install', 'action'=>'reinstallDocker("chat");'],
		['icon'=>'ca_fa-edit', 'action'=>'edit();'],
		['icon'=>'ca_fa-update', 'action'=>'update();'],
		['divider'=>true],
	];
	eval($code);
	return array_column($actionsContext, 'action');
}
if ($found) {
	$plain = ['reinstallDocker("chat");', 'edit();', 'update();'];
	$asked = ['caConfirmComments(function(){reinstallDocker("chat");});', 'edit();', 'update();'];
	eq('moderator comment asks before an install', $asked, caTestActions($match[0], null, 'x', ''));
	eq('CA comment asks before an install', $asked, caTestActions($match[0], null, '', 'x'));
	eq('no comment does not ask', $plain, caTestActions($match[0], null, '', ''));
	eq('language disclaimer does not ask', $plain, caTestActions($match[0], 'French', 'x', ''));
}
suite_done();
