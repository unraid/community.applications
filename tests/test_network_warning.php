<?php
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
caTestLoadFunctions('include/helpers.php', ['caNetworkWarning', 'caRemoveNetworkWarning', 'caAddNetworkWarning']);

$network = "This template is set up to use a custom network. You may have to adjust the network or IP address etc to match your system";

$out = caRemoveNetworkWarning(['CAComment'=>$network]);
eq("The warning is removed", "", $out['CAComment']);
eq("CustNet is true", true, $out['CustNet']);
eq("The warning returns in the sidebar", $network, caAddNetworkWarning($out)['CAComment']);
eq("Period and any spaces after it go too", "Other note", caRemoveNetworkWarning(['CAComment'=>"$network   .    Other note"])['CAComment']);
eq("Spaces without a period go too", "Other note", caRemoveNetworkWarning(['CAComment'=>"$network   Other note"])['CAComment']);
foreach (["Other note.", "Really?", "Wait..."] as $note) {
	eq("'$note' is kept as written in front", "$note $network", caAddNetworkWarning(['CustNet'=>true, 'CAComment'=>"$note  "])['CAComment']);
}
eq("A period is added when the comment has none", "No period. $network", caAddNetworkWarning(['CustNet'=>true, 'CAComment'=>"No period  "])['CAComment']);
eq("A template without the warning is unchanged", ['CAComment'=>'Other note.  '], caAddNetworkWarning(['CAComment'=>'Other note.  ']));

$skin = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin.php');
$popup = strstr($skin, "function getPopupDescriptionSkin(");
$add = strpos($popup, '$template = caAddNetworkWarning($template);');
$display = strpos($popup, 'displayPopup($template)');
ok("The sidebar adds the warning before it is drawn", $add !== false && $display !== false && $add < $display);
suite_done();
