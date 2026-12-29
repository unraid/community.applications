<?php
/* Which apps are on the home page: appOfDay picks them for each row, checkRandomApp says which
   apps may be there at all. */
require_once __DIR__ . "/sandbox.php";

foreach ([
	["a normal app",[],true],
	["CA itself",["Name"=>"Community Applications"],false],
	["a tag of another app",["BranchName"=>"beta"],false],
	["an app that is not displayable",["Displayable"=>false],false],
	["an incompatible app",["Compatible"=>false],false],
	["a blacklisted app",["Blacklist"=>true],false],
	["a deprecated app",["Deprecated"=>true],false],
] as [$name,$values,$expected]) eq("may be on the home page: $name",$expected,checkRandomApp(app($values)));
$caSettings['hideIncompatible'] = $caSettings['hideDeprecated'] = "false";
eq("incompatible and deprecated apps may be there when the settings show them",[true,true],[checkRandomApp(app(["Compatible"=>false])),checkRandomApp(app(["Deprecated"=>true]))]);
eq("a blacklisted app never",false,checkRandomApp(app(["Blacklist"=>true])));
$caSettings['hideIncompatible'] = $caSettings['hideDeprecated'] = "true";

/** The names of the apps that this row shows. */
function row(string $type, array $apps, int $max = 10): array {
	$_POST['maxHomeApps'] = (string)$max;
	$GLOBALS['caSettings']['startup'] = $type;
	feed(...$apps);
	return array_map(fn($id) => $GLOBALS['templates'][$id]['Name'],appOfDay($GLOBALS['templates']));
}
$new = 1600000000;
eq("recently added: newest first, without apps from before the first feed",["newest","newer"],row("onlynew",[
	app(["Name"=>"newer","FirstSeen"=>$new]),app(["Name"=>"newest","FirstSeen"=>$new + 9]),app(["Name"=>"old","FirstSeen"=>1]),app(["Name"=>"hidden","FirstSeen"=>$new + 10,"Blacklist"=>true]),
]));
eq("a row has no more apps than fit",["c","b"],row("onlynew",[app(["Name"=>"a","FirstSeen"=>$new]),app(["Name"=>"b","FirstSeen"=>$new + 1]),app(["Name"=>"c","FirstSeen"=>$new + 2])],2));

eq("spotlight: newest first, only apps with a date",["feb","jan"],row("spotlight",[app(["Name"=>"jan","RecommendedDate"=>100]),app(["Name"=>"none"]),app(["Name"=>"feb","RecommendedDate"=>200])]));

$trends = [1,2,3,4,5,6];
$popular = fn($name,$trend,$more = []) => app($more + ["Name"=>$name,"trending"=>$trend,"trendDelta"=>$trend,"trends"=>$trends,"downloads"=>200000]);
eq("top new installs: highest first, with enough history and downloads, each image once",["high","low"],row("topperforming",[
	$popular("low",1),$popular("high",9),$popular("same image",8,["Repository"=>"someone/high"]),
	$popular("short",10,["trends"=>[1,2,3,4,5]]),$popular("few",11,["downloads"=>100000]),$popular("steam",12,["Repository"=>"ich777/steamcmd:game"]),
]));
eq("trending: biggest change first, with enough downloads, each image once",["up","down"],row("trending",[
	$popular("down",-2),$popular("up",5),$popular("same image",4,["Repository"=>"someone/up"]),
	$popular("short",10,["trends"=>[1,2]]),$popular("few",11,["downloads"=>10000]),$popular("steam",12,["Repository"=>"ich777/steamcmd:game"]),
]));

$plugin = fn($name,$downloads,$more = []) => app($more + ["Name"=>$name,"Plugin"=>true,"PluginURL"=>"https://x/$name.plg","Repository"=>"https://x/$name.plg","downloads"=>$downloads]);
$apps = [$plugin("some",5),$plugin("most",50),$plugin("Unraid Patch",99),$plugin("none",0),app(["Name"=>"container","downloads"=>1000])];
eq("popular plugins: most downloads first, no containers",["most","some"],row("topPlugins",$apps));
$caSettings['featuredDisable'] = "yes";
eq("popular plugins: Unraid Patch is there when the featured row is off",["Unraid Patch","most","some"],row("topPlugins",$apps));
boxFile("/var/log/plugins/unraid.patch.plg");
clearstatcache();
eq("popular plugins: but not once it is installed",["most","some"],row("topPlugins",$apps));
$caSettings['featuredDisable'] = "no";

// Featured apps that are already installed are not shown, unless there is an update.
$caSettings['dockerRunning'] = true;
writeJsonFile($caPaths['info'],[["Name"=>"x","Image"=>"someone/installed:latest"]]);
$apps = [app(["Name"=>"container","Featured"=>1]),app(["Name"=>"installed","Featured"=>3]),$plugin("plugin",1,["Featured"=>2]),app(["Name"=>"normal"])];
unset($apps[3]['Featured']);
eq("featured: in order, without the installed container",["plugin","container"],row("featured",$apps));
boxPlugin("/var/log/plugins/plugin.plg",["version"=>"2025.01.01"]);
clearstatcache();
eq("featured: without the installed plugin",["container"],row("featured",$apps));
boxPlugin("/tmp/plugins/plugin.plg",["version"=>"2025.02.01"]);
clearstatcache();
eq("featured: with the installed plugin when it has an update",["plugin","container"],row("featured",$apps));

// Random apps stay the same for a day.
@unlink($caPaths['appOfTheDay']);
$apps = array_map(fn($i) => app(["Name"=>"app$i"]),range(1,40));
$first = row("random",$apps,5);
eq("random: as many as fit, all different",5,count(array_unique($first)));
eq("random: the same ones later that day",$first,row("random",$apps,5));
$ids = readJsonFile($caPaths['appOfTheDay']);
$apps[$ids[0]]['Blacklist'] = true;
$second = row("random",$apps,5);
ok("random: new ones when one of them may no longer be shown",count($second) === 5 && ! in_array($apps[$ids[0]]['Name'],$second));
touch($caPaths['appOfTheDay'],time() - 2 * 86400);
clearstatcache();
srand(1);
row("random",$apps,5);
clearstatcache();
ok("random: new ones the next day",filemtime($caPaths['appOfTheDay']) > time() - 60);

suite_done();
