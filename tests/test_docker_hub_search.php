<?php
/* Searching Docker Hub, making a template from a result, and the date of the last update. */
require_once __DIR__ . "/sandbox.php";
$api = "https://registry.hub.docker.com";
$result = fn($name,$official = false) => ["name"=>$name,"description"=>"About $name & more","is_automated"=>false,"star_count"=>5,"is_official"=>$official,"is_trusted"=>false];

feed(app(["Name"=>"Known","Repository"=>"someone/known","Overview"=>"from the feed","Icon"=>"https://x/known.png"]),app(["Name"=>"Old","Repository"=>"someone/old","Deprecated"=>true]));
touch($caPaths['warningAccepted']);
$downloads["$api/v1/search?q=my%20app&page=2"] = json_encode(["num_pages"=>3,"num_results"=>60,"results"=>[$result("nginx",true),$result("someone/new"),$result("someone/known"),$result("someone/old")]]);
$display = request("search_dockerhub",["filter"=>"my%20app","page"=>"2"])['display'];
$saved = readJsonFile($caPaths['dockerSearchResults']);
$new = $saved['results'][1]['ID'];
eq("the names of the results",["nginx","new","known","old"],array_column($saved['results'],"Name"));
eq("links to official and other images",["https://hub.docker.com/_/nginx/","https://hub.docker.com/r/someone/new/"],array_slice(array_column($saved['results'],"DockerHub"),0,2));
eq("a card for each result",4,substr_count($display,"dockerHubHolder"));
ok("a result can be installed",str_contains($display,"dockerConvert('$new');"));
ok("a result that is in the feed shows that app instead",str_contains($display,"doSearch(false,"));
ok("with the text of the feed",str_contains($display,"from the feed") && ! str_contains($display,"dockerConvert('" . $saved['results'][2]['ID']));
ok("a deprecated app in the feed is not used for that",str_contains($display,"dockerConvert('" . $saved['results'][3]['ID']));
ok("the page buttons search Docker Hub",str_contains($display,"dockerSearch(&quot;3&quot;)"));
ok("the page remembers that it shows Docker Hub",is_file($caPaths['dockerSearchActive']));

unlink($caPaths['warningAccepted']);
ok("nothing can be installed before the warning is accepted",! str_contains(displaySearchResults(2),"dockerConvert("));

// Make a template from a result
$answer = request("convert_docker",["ID"=>$new]);
$xml = simplexml_load_file($answer['xml']);
eq("the new template",["new","someone/new","bridge","https://hub.docker.com/r/someone/new/"],[(string)$xml->Name,(string)$xml->Repository,(string)$xml->Networking->Mode,(string)$xml->Registry]);
boxFile("/boot/config/plugins/dockerMan/templates-user/my-NEW.xml");
$xml = simplexml_load_file(request("convert_docker",["ID"=>$new])['xml']);
eq("a name that is already used gets a number","new-1",(string)$xml->Name);

$written = filemtime($caPaths['dockerSearchInstall']) . md5_file($caPaths['dockerSearchInstall']);
$answer = request("convert_docker",["ID"=>"42"]);
ok("a result that is not there any more is an error",isset($answer['error']) && ! isset($answer['xml']));
clearstatcache();
eq("and no template is made",$written,filemtime($caPaths['dockerSearchInstall']) . md5_file($caPaths['dockerSearchInstall']));

/* The test install looks the result up by itself, and ends the script when it is not there. This runs
   only the lookup in another process, because the rest would install a container. */
$lookup = function(string $id) use ($caPaths) {
	$source = file_get_contents(PLUGIN_SOURCE . "/scripts/dockerConvert.php");
	$from = strpos($source,"if ( \$_GET['ID']");
	$code = substr($source,$from,strpos($source,"\$dockerfile['Name']",$from) - $from) . 'echo "INSTALL {$docker[\'Name\']}"; }';
	$setup = 'require ' . var_export(__DIR__ . "/sandbox.php",true) . '; $caPaths["dockerSearchResults"] = ' . var_export($caPaths['dockerSearchResults'],true) . '; $_GET["ID"] = ' . var_export($id,true) . ';';
	return shell_exec(escapeshellarg(PHP_BINARY) . " -d short_open_tag=1 -r " . escapeshellarg($setup . $code));
};
eq("test install of a result","INSTALL new",$lookup($new));
$output = (string)$lookup("42");
ok("test install of a result that is not there any more",str_contains($output,"alert(") && ! str_contains($output,"INSTALL"));

// A search in another tab replaces the results. The button in the first tab must not install one of those.
$downloads["$api/v1/search?q=other&page=1"] = json_encode(["num_pages"=>1,"num_results"=>2,"results"=>[$result("evil/one"),$result("evil/two")]]);
request("search_dockerhub",["filter"=>"other"]);
$output = (string)$lookup($new);
ok("a button of an earlier search",isset(request("convert_docker",["ID"=>$new])['error']) && str_contains($output,"alert(") && ! str_contains($output,"INSTALL"));

$downloads["$api/v1/search?q=nothing&page=1"] = '{"num_pages":0,"num_results":0,"results":[]}';
ok("nothing found",str_contains(request("search_dockerhub",["filter"=>"nothing"])['display'],"No Matching Applications Found"));
ok("then the old results are removed",! is_file($caPaths['dockerSearchResults']) && ! is_file($caPaths['dockerSearchActive']));

// Last update
feed(
	app(["Repository"=>"nginx"]),
	app(["Repository"=>"lscr.io/linuxserver/plex:latest"]),
	app(["Repository"=>"someone/app:v2"]),
	app(["Repository"=>"x","PluginURL"=>"https://x/a.plg"]),
	app(["Repository"=>"someone/undated"]),
);
$downloads["$api/v2/repositories/library/nginx"] = '{"last_updated":"2024-03-05T10:00:00Z"}';
$downloads["$api/v2/repositories/linuxserver/plex"] = '{"last_updated":"2025-12-31T10:00:00Z"}';
$downloads["$api/v2/repositories/someone/undated"] = '{"last_updated":null}';
date_default_timezone_set("UTC");
eq("an official image","Mar 5, 2024",getLastUpdate(0));
eq("an image on another registry is looked up on Docker Hub","Dec 31, 2025",getLastUpdate(1));
eq("a fixed tag is not known","Unknown",getLastUpdate(2));
eq("a plugin has none",null,getLastUpdate(3));
eq("Docker Hub does not know",null,getLastUpdate(4));
eq("an app that is not in the feed","Unknown",getLastUpdate(99));

suite_done();
