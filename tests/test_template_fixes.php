<?php
/* What CA corrects in a template from the feed, and which apps can run on this server. */
require_once __DIR__ . "/sandbox.php";

/** Run fixTemplates on an app with these values. */
function fixed(array $values): array {
	return fixTemplates($values + ["MinVer"=>null,"Date"=>null,"FirstSeen"=>null]);
}
eq("the oldest version for a container is 6.0","6.0",fixed([])['MinVer']);
eq("the oldest version for a plugin is 6.1","6.1",fixed(["Plugin"=>true])['MinVer']);
eq("a version in the template is kept","6.12.4",fixed(["Plugin"=>true,"MinVer"=>"6.12.4"])['MinVer']);

$start = 1538357652; // when the first feed was made
eq("the date is the newer of Date and FirstSeen",$start + 100,fixed(["Date"=>$start + 100,"FirstSeen"=>$start])['Date']);
eq("DateInstalled is used when there is no date",500,fixed(["DateInstalled"=>500])['Date']);
eq("a DateInstalled that is not a number is not used",0,fixed(["DateInstalled"=>"yesterday"])['Date']);
eq("the date 1 means there is no date",null,fixed(["Date"=>1])['Date']);
$app = fixed(["FirstSeen"=>$start + 5]);
eq("an app without an update since it was added is new",[true,null],[$app['BrandNewApp'] ?? false,$app['Date']]);
eq("an app from before the first feed is not new",false,fixed(["FirstSeen"=>$start - 5])['BrandNewApp'] ?? false);

// The feed sends the text "false", which PHP sees as true.
foreach (["false"=>false,"FALSE"=>false,"no"=>false,""=>false,"true"=>true,"1"=>true] as $text => $expected) {
	$app = fixed(["Deprecated"=>(string)$text,"Blacklist"=>(string)$text]);
	eq("Deprecated and Blacklist '$text' in a template",[$expected,$expected],[$app['Deprecated'],$app['Blacklist']]);
}
eq("deprecated on versions after DeprecatedMaxVer",true,fixed(["DeprecatedMaxVer"=>"6.12.99"])['Deprecated']);
eq("not deprecated on DeprecatedMaxVer itself",false,fixed(["DeprecatedMaxVer"=>"7.0.0"])['Deprecated']);

$config = fn($text) => ["@attributes"=>["Name"=>"x","Description"=>$text],"value"=>"1"];
$app = fixed(["Config"=>[$config("Container Path: /config"),$config("Container Port: 80"),$config("Where the movies are")]]);
eq("the descriptions that dockerMan makes are removed",["","","Where the movies are"],array_map(fn($c) => $c['@attributes']['Description'],$app['Config']));
$app = fixed(["Config"=>$config("Container Variable: PUID")]);
eq("also when there is only one setting","",$app['Config']['@attributes']['Description']);
noWarnings("fixTemplates gives no PHP warnings");

// versionCheck. The server has 7.0.0.
foreach ([
	["no limits",[],true],
	["MinVer is this version",["MinVer"=>"7.0.0"],true],
	["MinVer is newer",["MinVer"=>"7.0.1"],false],
	["MinVer is older",["MinVer"=>"6.9"],true],
	["MinVer 6.12 is older than 7",["MinVer"=>"6.12.10"],true],
	["MaxVer is this version",["MaxVer"=>"7.0.0"],true],
	["MaxVer is older",["MaxVer"=>"6.12.99"],false],
	["between MinVer and MaxVer",["MinVer"=>"6.12","MaxVer"=>"7.1"],true],
	["this plugin version is incompatible",["IncompatibleVersion"=>"2025.01.01","pluginVersion"=>"2025.01.01"],false],
	["another plugin version is incompatible",["IncompatibleVersion"=>"2025.01.01","pluginVersion"=>"2025.01.02"],true],
	["one of a list of incompatible versions",["IncompatibleVersion"=>["2024.01.01","2025.01.01"],"pluginVersion"=>"2025.01.01"],false],
] as [$name,$template,$expected]) eq("versionCheck: $name",$expected,versionCheck($template));
$caSettings['unRaidVersion'] = "7.0.0-rc.1";
eq("versionCheck: a release candidate is older than its release",false,versionCheck(["MinVer"=>"7.0.0"]));
$caSettings['unRaidVersion'] = "7.0.0";
noWarnings("versionCheck gives no PHP warnings");

eq("getAuthor: the owner of the image","linuxserver",getAuthor(["Repository"=>"linuxserver/plex"]));
eq("getAuthor: the registry is not the author","linuxserver",getAuthor(["Repository"=>"lscr.io/linuxserver/plex:latest"]));
eq("getAuthor: an image on ghcr.io","someone",getAuthor(["Repository"=>"ghcr.io/someone/app"]));
eq("getAuthor: an official image","nginx",getAuthor(["Repository"=>"library/nginx:1.27"]));
eq("getAuthor: the template names the author, without HTML","Bob",getAuthor(["Author"=>"<b>Bob</b>","Repository"=>"x/y"]));
eq("getAuthor: a plugin","Andrew",getAuthor(["PluginURL"=>"https://x/a.plg","PluginAuthor"=>"Andrew","Repository"=>"x"]));
eq("getAuthor: a plugin without an author","",getAuthor(["PluginURL"=>"https://x/a.plg","Repository"=>"x"]));

eq("categoryList: one","Tools",categoryList("Tools:"));
eq("categoryList: two","Tools, Media",categoryList("Tools: Media:"));
eq("categoryList: a subcategory","MediaServer:Video",categoryList("MediaServer:Video"));
eq("categoryList: a card shows two and the number of others","Tools, Media,  and 2 more",categoryList("Tools: Media: Backup: Network:"));
eq("categoryList: the sidebar shows all","Tools, Media, Backup, Network",categoryList("Tools: Media: Backup: Network:",true));

eq("languageAuthorList: up to three are shown","a, b, c",languageAuthorList("a, b, c"));
eq("languageAuthorList: the number of others","a, b and 2 more",languageAuthorList("a, b, c, d"));

eq("getDownloads: a rounded number","More than 1,000,000",getDownloads(1234567));
eq("getDownloads: exactly on a limit","More than 500",getDownloads(1000));
eq("getDownloads: just over a limit","More than 1,000",getDownloads(1001));
eq("getDownloads: very many","More than 10,000,000,000",getDownloads(20000000000));
eq("getDownloads: few are not shown","",getDownloads(42));
eq("getDownloads: few are shown when asked for",42,getDownloads(42,true));

$port = fn($value,$default = "") => ["@attributes"=>["Type"=>"Port","Default"=>$default],"value"=>$value];
$path = ["@attributes"=>["Type"=>"Path","Default"=>"/data"],"value"=>"/data"];
eq("portsUsed: the port, or else its default",'["8080","443"]',portsUsed(["Network"=>"bridge","Config"=>[$port("8080","80"),$path,$port("","443")]]));
eq("portsUsed: no ports are mapped on another network","[]",portsUsed(["Network"=>"host","Config"=>[$port("80")]]));
eq("portsUsed: no template","[]",portsUsed(false));
noWarnings("the other helpers give no PHP warnings");

// addMissingVars
$app = addMissingVars(["Name"=>"plex","Plugin"=>false,"Beta"=>0]);
eq("addMissingVars: what is there is kept",["plex",false,0],[$app['Name'],$app['Plugin'],$app['Beta']]);
ok("addMissingVars: what is missing becomes null",array_key_exists("Requires",$app) && $app['Requires'] === null);
eq("addMissingVars: anything else than a list is returned as it is",[false,"text"],[addMissingVars(false),addMissingVars("text")]);

suite_done();
