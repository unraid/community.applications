<?php
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
caTestLoadFunctions('include/helpers.php', ['caNetworkWarning', 'caRemoveNetworkWarning']);

$network = "This template is set up to use a custom network. You may have to adjust the network or IP address etc to match your system";

$out = caRemoveNetworkWarning(['CAComment'=>$network]);
eq("The warning is removed", "", $out['CAComment']);
eq("CustNet is true", true, $out['CustNet']);
eq("Period and any spaces after it go too", "Other note", caRemoveNetworkWarning(['CAComment'=>"$network   .    Other note"])['CAComment']);
eq("Spaces without a period go too", "Other note", caRemoveNetworkWarning(['CAComment'=>"$network   Other note"])['CAComment']);
eq("A template without the warning is unchanged", ['CAComment'=>'Other note.  '], caRemoveNetworkWarning(['CAComment'=>'Other note.  ']));

$skin = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin.php');
$helpers = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin_helpers.php');
ok("The sidebar does not show the warning", !preg_match('/NetworkWarning|CustNet|set up to use a custom network/', $skin.$helpers));
ok("The sidebar still shows other comments", substr_count($skin, '<?= $CACommentBlock ?>') === 1);
suite_done();
