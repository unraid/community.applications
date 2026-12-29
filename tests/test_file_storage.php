<?php
/* Reading and writing CA's own files, and downloading. The downloads read file:// addresses, so
   the real download_url runs without a network. */
const REAL_DOWNLOADS = true;
require_once __DIR__ . "/sandbox.php";
$dir = $caPaths['tempFiles'];
$data = ["one"=>1,"list"=>["a","b"],"text"=>"Ünïcode / \"quotes\"","nothing"=>null,"yes"=>true];

writeJsonFile("$dir/data.json",$data);
eq("a list comes back exactly as it was written",$data,readJsonFile("$dir/data.json"));
ok("the file is in PHP's own format",unserialize(file_get_contents("$dir/data.json")) === $data);
$caPaths['humanReadable'] = true;
writeJsonFile("$dir/data.json",$data);
$caPaths['humanReadable'] = false;
ok("the debug setting humanReadable writes JSON",json_decode(file_get_contents("$dir/data.json"),true) === $data);
eq("JSON is read as well",$data,readJsonFile("$dir/data.json"));
foreach (["{broken","","null","5",'"text"',"true","b:1;","i:5;"] as $broken) {
	file_put_contents("$dir/broken.json",$broken);
	eq("a damaged file is an empty list: '$broken'",[],readJsonFile("$dir/broken.json"));
}
eq("a file that does not exist is an empty list",[],readJsonFile("$dir/missing.json"));
writeJsonFile("$dir/data.json",[]);
eq("an empty list",[],readJsonFile("$dir/data.json"));

// Unraid's plugin script reads templates.json, so that has to be JSON with the plugins only.
writeJsonFile($caPaths['community-templates-info'],[
	["Name"=>"container","Plugin"=>false,"PluginURL"=>null,"Support"=>"https://a"],
	["Name"=>"plugin","Plugin"=>true,"PluginURL"=>"https://x/p.plg","Support"=>"https://b"],
]);
eq("saving the feed also saves the support links of the plugins",[["PluginURL"=>"https://x/p.plg","Support"=>"https://b"]],
	array_values(json_decode(file_get_contents($caPaths['community-templates-info-old']),true)));
unset($GLOBALS['templates']);
getGlobals();
eq("getGlobals reads the saved feed",["container","plugin"],array_column($GLOBALS['templates'],"Name"));
$GLOBALS['templates'] = ["already here"];
getGlobals();
eq("getGlobals does not read it a second time",["already here"],$GLOBALS['templates']);
unlink($caPaths['community-templates-info']);
getGlobals();
eq("getGlobals without a feed is an empty list",[],$GLOBALS['templates']);

eq("ca_file_put_contents returns the size",5,ca_file_put_contents("$dir/file.txt","hello"));
eq("the file has the text","hello",file_get_contents("$dir/file.txt"));
ok("no temporary file is left",! file_exists("$dir/file.txt~"));
ca_file_put_contents("$dir/file.txt","bye");
eq("a second write replaces the text","bye",file_get_contents("$dir/file.txt"));
unset($GLOBALS['script']);
eq("a folder that does not exist gives false",false,ca_file_put_contents("$dir/no'folder/file.txt","x"));
ok("the page then shows an alert",str_starts_with($GLOBALS['script'] ?? "","alert('Failed to write to "));
ok("a quote in the name cannot end that alert",substr_count($GLOBALS['script'],"'") === 2);
unset($GLOBALS['script']);

$settings = ["maxPerPage"=>"24","favourite"=>"Bob Repository","display"=>["theme"=>"black","locale"=>""]];
write_ini_file("$dir/settings.cfg",$settings);
eq("an ini file comes back as it was written",$settings,parse_ini_file("$dir/settings.cfg",true));

$one = randomFile();
$two = randomFile();
ok("randomFile makes a new file in CA's folder each time",$one !== $two && is_file($one) && is_file($two) && dirname($one) === $dir);

// Downloads
file_put_contents("$dir/remote.json",'{"applist":[1,2]}');
eq("download_url returns the content",'{"applist":[1,2]}',download_url("file://$dir/remote.json"));
download_url("file://$dir/remote.json","$dir/saved.json");
eq("download_url saves it","{\"applist\":[1,2]}",file_get_contents("$dir/saved.json"));
eq("a download that fails gives false",false,download_url("file://$dir/nothing-here","$dir/saved.json"));
ok("and removes the old file",! file_exists("$dir/saved.json"));

eq("download_json returns the list",["applist"=>[1,2]],download_json("file://$dir/remote.json","$dir/saved.json"));
eq("download_json saves it for readJsonFile",["applist"=>[1,2]],readJsonFile("$dir/saved.json"));
eq("download_json gives false when the download fails",false,download_json("file://$dir/nothing-here","$dir/saved.json"));
ok("and removes the old file as well",! file_exists("$dir/saved.json"));

// When the counting proxy is down, CA downloads from the address itself.
$caPaths['pluginProxy'] = "file:///not-there/";
eq("without the proxy the real address is used",'{"applist":[1,2]}',download_url("file:///not-there/file://$dir/remote.json"));

noWarnings("no PHP warnings");
suite_done();
