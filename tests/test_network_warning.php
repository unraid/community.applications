<?php
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
caTestLoadFunctions('include/helpers.php', ['caNetworkWarning', 'caRemoveNetworkWarning', 'caAddNetworkWarning']);

$network = "This template is set up to use a custom network. You may have to adjust the network or IP address etc to match your system";

$out = caRemoveNetworkWarning(['CAComment'=>$network]);
eq("The warning is removed", "", $out['CAComment']);
eq("CustNet is true", true, $out['CustNet']);
eq("The warning returns in the sidebar", $network, caAddNetworkWarning($out)['CAComment']);
eq("Adding twice does not repeat it", $network, caAddNetworkWarning(caAddNetworkWarning($out))['CAComment']);
eq("A saved copy with the text shows it once", $network, caAddNetworkWarning(['CAComment'=>$network])['CAComment']);

eq("Period and any spaces after it go too", "Other note", caRemoveNetworkWarning(['CAComment'=>"$network   .    Other note"])['CAComment']);
eq("Spaces without a period go too", "Other note", caRemoveNetworkWarning(['CAComment'=>"$network   Other note"])['CAComment']);
eq("Another comment is kept in front", "Other note. $network", caAddNetworkWarning(['CustNet'=>true, 'CAComment'=>"Other note.  "])['CAComment']);
eq("A template without the warning is unchanged", ['CAComment'=>'Other note.  '], caAddNetworkWarning(['CAComment'=>'Other note.  ']));
suite_done();
