<?php
/* notices.php shows a warning for an app that is installed, when its conditions are met. */
require_once __DIR__ . "/sandbox.php";

$source = file_get_contents(PLUGIN_SOURCE . "/scripts/notices.php");
$noticesSource = sandboxPaths(str_replace("?>","",substr($source,strpos($source,"function debug1"))));
$paths = ["notices"=>box("/tmp/notices.json"),"dismiss"=>box("/boot/dismissed.json"),"local"=>"","notices_remote"=>"https://x/notices.json"];
$local = $debugging = $sendNotification = false;

/** The IDs of the notices that the script shows. */
function shown(array $notices): array {
	global $paths;
	writeJsonFile($paths['notices'],$notices);
	return array_column(scan(),"ID");
}
function scan(string $do = "scan"): ?array {
	foreach (array_keys($GLOBALS) as $variable) global $$variable;
	$action = $do;
	ob_start();
	eval($main);
	return json_decode(ob_get_clean(),true);
}
/* The script has two functions, and then the code that runs. */
$split = strpos($noticesSource,"switch (\$action)");
eval(substr($noticesSource,0,$split));
$main = substr($noticesSource,$split);
$conditionsMet = true; // the function of that name changes the global
$make = fn($id,$conditions = []) => ["ID"=>$id,"email"=>"","Conditions"=>$conditions];

boxFile("/etc/unraid-version","version=\"7.0.0\"\n");
boxPlugin("/var/log/plugins/p.plg",["version"=>"2025.05.05","pluginURL"=>"https://x/p.plg"]);
boxPlugin("/var/log/plugins/q.plg",["version"=>"2025.05.05","pluginURL"=>"https://x/q.plg"]);
$dockerRunning = false;

eq("a plugin that is not installed",[],shown(["other.plg"=>$make(1)]));
eq("every notice that applies is shown",[1,2],shown(["p.plg"=>$make(1),"other.plg"=>$make(9),"q.plg"=>$make(2)]));
eq("the address has to match",[1],shown(["https://x/p.plg"=>$make(1),"https://fork/q.plg"=>$make(2)]));

// Compare the version of the plugin, with every way to write the operator
foreach ([
	"less"             => [["<","lt"],false,false,true],
	"less or equal"    => [["<=","=<","le"],false,true,true],
	"equal"            => [["=","==","eq"],false,true,false],
	"not equal"        => [["!=","<>","ne"],true,false,true],
	"greater or equal" => [[">=","=>","ge"],true,true,false],
	"greater"          => [[">","gt"],true,false,false],
] as $name => [$operators,$older,$same,$newer]) {
	foreach ($operators as $operator) {
		$met = array_map(fn($version) => (bool)shown(["p.plg"=>$make(1,["plugin"=>[[$operator,$version]]])]),["2025.01.01","2025.05.05","2025.09.09"]);
		eq("$name: $operator",[$older,$same,$newer],$met);
	}
}
eq("all conditions have to be met",[],shown(["p.plg"=>$make(1,["plugin"=>[[">","2025.01.01"],["<","2025.02.01"]]])]));
eq("the version of Unraid",[1],shown(["p.plg"=>$make(1,["unraid"=>[[">=","7.0.0"]]]),"q.plg"=>$make(2,["unraid"=>[["<","7.0.0"]]])]));

// Containers
$dockerRunning = true;
$DockerClient = new class { function getDockerContainers() { return [["Image"=>"other/x:latest"],["Image"=>"some/app:v2"]]; } };
eq("any version of an image, also when it is not the first container",[1],shown(["some/app:*"=>$make(1),"none/app:*"=>$make(2)]));
eq("one version of an image",[1,3],shown(["some/app:v2"=>$make(1),"some/app:v1"=>$make(2),"other/x"=>$make(3)]));

// Dismiss
$_POST['ID'] = 1;
scan("dismiss");
eq("a dismissed notice is not shown again",[2],shown(["p.plg"=>$make(1),"q.plg"=>$make(2)]));

suite_done();
