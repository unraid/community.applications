<?php
/* Opening Info copies everything inside #caCredits into the sidebar. If a tag in there is
   not closed, the templates after it are copied too. CA then finds the settings form, takes
   Info for Settings, and hides the close button. */
require_once __DIR__.'/lib.php';
$source = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin.html');
$html = preg_replace('/<\?.*?\?>/s', '', $source);
$page = Dom\HTMLDocument::createFromString("<!DOCTYPE html><html><body>$html</body></html>", LIBXML_NOERROR);
$info = $page->getElementById('caCredits');
ok('skin.html has the Info panel', $info !== null);
foreach (['#caReadme'=>'ReadMe', '#caStatisticsTemplate'=>'Statistics', '.ca_settingsForm'=>'Settings'] as $selector=>$name) {
	$view = $page->querySelector($selector);
	ok("skin.html has the $name view", $view !== null);
	ok("the $name view is not inside the Info panel", ! $info->contains($view));
	ok("the $name view is in the same hidden holder as the Info panel", $info->parentElement->classList->contains('ca_hide') && $info->parentElement->contains($view));
}
ok('the Info panel shows no broken tag', ! preg_match('/[<>]/', $info->textContent));
suite_done();
