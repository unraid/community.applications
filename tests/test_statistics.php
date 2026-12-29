<?php
/* The numbers in the statistics window. */
require_once __DIR__ . "/sandbox.php";
date_default_timezone_set("UTC");
feed(
	app(["Name"=>"a"]),
	app(["Name"=>"b","Official"=>true]),
	app(["Name"=>"with tags","BranchID"=>[1]]),
	app(["Name"=>"plugin","Plugin"=>true,"PluginURL"=>"https://x/p.plg","Repository"=>"https://x/p.plg"]),
	app(["Name"=>"same file name","Plugin"=>true,"PluginURL"=>"https://y/p.plg","Repository"=>"https://y/p.plg"]),
	app(["Name"=>"old","Deprecated"=>true]),
	app(["Name"=>"bad","Blacklist"=>true,"Deprecated"=>true]),
	app(["Name"=>"future","Compatible"=>false]),
	app(["Name"=>"mine","Private"=>true]),
);
$downloads[$caPaths['statisticsURL']] = json_encode(["caFixed"=>12,"fixedTemplates"=>["repo"=>["error"]]]);
writeJsonFile($caPaths['repositoryList'],["one"=>[],"two"=>[]]);
writeJsonFile($caPaths['invalidXML_txt'],[["Name"=>"broken"]]);
writeJsonFile($caPaths['lastUpdated-old'],["last_updated_timestamp"=>1700000000]);
file_put_contents($caPaths['currentServer'],"Primary Server");

$html = request("statistics")['statistics'];
$rows = [];
preg_match_all("~<td class='ca_table'>(.*?)</td>\s*<td class='ca_stat'>(.*?)</td>~s",$html,$found,PREG_SET_ORDER);
foreach ($found as $row) $rows[trim(strip_tags($row[1]))] = trim(strip_tags($row[2]));
eq("the numbers",[
	"Last Change To Application Feed" => "November 14, 2023 @ 10:13 pmPrimary Server",
	"Docker Applications"         => "5",
	"Plugin Applications"         => "2",
	"Templates"                   => "7",
	"Official Containers"         => "1",
	"Repositories"                => "2",
	"Private Docker Applications" => "1",
	"Invalid Templates"           => "1",
	"Template Errors"             => "12+",
	"Blacklisted Apps"            => "1",
	"Incompatible Applications"   => "1",
	"Deprecated Applications"     => "1",
],$rows);
eq("the template errors are saved for their own window",["repo"=>["error"]],readJsonFile($caPaths['fixedTemplates_txt']));
eq("plugins with the same file name are saved",["p.plg"=>1],readJsonFile($caPaths['pluginDupes']));
$downloaded = [];
request("statistics");
eq("the statistics are downloaded once",[],$downloaded);
file_put_contents($caPaths['currentServer'],"Backup Server");
ok("the backup server has a warning",str_contains(request("statistics")['statistics'],"ca_serverWarning"));

// Moderation is applied to the saved feed again, because it depends on the version of Unraid.
$caSettings['unRaidVersion'] = "7.0.0";
feed(
	app(["Name"=>"needs newer","MinVer"=>"7.1","Compatible"=>true]),
	app(["Name"=>"ended","MaxVer"=>"6.12","Featured"=>1]),
	app(["Name"=>"deprecated now","DeprecatedMaxVer"=>"6.12.99"]),
	app(["Name"=>"uninstall only","CAMinVer"=>"7.0.0"]),
	app(["Name"=>"comment","CaComment"=>"new","ModeratorComment"=>"old"]),
);
moderateTemplates();
eq("an app that needs a newer or older Unraid is incompatible",[false,false,true],array_column(array_slice($templates,0,3),"Compatible"));
eq("an app for older versions is not featured",false,$templates[1]['Featured']);
eq("an app is deprecated after DeprecatedMaxVer",true,$templates[2]['Deprecated']);
eq("a plugin that Unraid has replaced can only be uninstalled",true,$templates[3]['UninstallOnly']);
eq("the comment of CA replaces the older one","new",$templates[4]['ModeratorComment']);
eq("the result is saved",$templates,readJsonFile($caPaths['community-templates-info']));

suite_done();
