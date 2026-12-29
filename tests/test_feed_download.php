<?php
/* DownloadApplicationFeed turns the feed into the list of apps that all of CA works with. */
require_once __DIR__ . "/sandbox.php";
$primary = $caPaths['application-feed'];
$backup = $caPaths['pluginProxy'] . $caPaths['application-feedBackup'];

/** Download a feed with these apps, and return the apps by name. */
function download(array $apps, array $repositories = []): array {
	$feed = ["applist"=>$apps,"last_updated_timestamp"=>1700000000,"categories"=>[["Cat"=>"Tools:","Des"=>"Tools"]],
		"repositories"=>$repositories,"blacklisted"=>["bad/image"=>"Unsafe"],"deprecated"=>["old/image"=>"Old"]];
	$GLOBALS['downloads'] = [$GLOBALS['primary']=>json_encode($feed)];
	$GLOBALS['downloaded'] = [];
	$GLOBALS['downloadResult'] = DownloadApplicationFeed();
	$byName = [];
	foreach ($GLOBALS['templates'] as $app) $byName[$app['Name'] . (isset($app['BranchName']) ? ":" . $app['BranchName'] : "")] = $app;
	return $byName;
}
$container = fn($values) => $values + ["Name"=>"plex","Repository"=>"linuxserver/plex","Repo"=>"linuxserver's Repository","FirstSeen"=>1600000000,"trending"=>null];

$apps = download([
	$container(["Name"=>"Home-Assistant  Core","CategoryList"=>["Tools","MediaServer-Video"]]),
	$container(["Name"=>"nocat"]),
	$container(["Name"=>"spot","CategoryList"=>["Tools"],"RecommendedRaw"=>"2024-01-15","CAComment"=>"One&zwj;Two"]),
	$container(["Name"=>"banned","CABlacklist"=>true]),
	$container(["Name"=>"hidden","hideFromCA"=>true]),
	$container(["Name"=>"trend","trends"=>[1,2,4],"UpdateMinVer"=>"7.0.0","MinVer"=>"6.9","RequiresFile"=>" /tmp/x "]),
	["Name"=>"French","Language"=>"French","Repo"=>"Languages","FirstSeen"=>1600000000,"trending"=>null],
	["Name"=>"My Plugin","Plugin"=>true,"PluginURL"=>"https://x/my.plg","PluginAuthor"=>"Bob","Repository"=>"","Repo"=>"Bob's Repository","FirstSeen"=>1600000000,"trending"=>null],
	["Name"=>"invalid","Repo"=>"Nobody"],
]);
eq("the download worked",true,$downloadResult);
eq("only the main server was asked",[$primary],$downloaded);
eq("the statistics show which server it was","Primary Server",file_get_contents($caPaths['currentServer']));
eq("hidden and invalid apps are left out",["Home-Assistant  Core","nocat","spot","banned","trend","French","My Plugin"],array_keys($apps));
eq("invalid apps are listed in the statistics",["invalid"],array_column(readJsonFile($caPaths['invalidXML_txt']),"Name"));
eq("the ID of an app is its place in the list",array_keys($templates),array_column($templates,"ID"));
eq("the list is saved",$templates,readJsonFile($caPaths['community-templates-info']));

$app = $apps["Home-Assistant  Core"];
eq("categories get the format with a colon","Tools: MediaServer:Video",$app['Category']);
eq("the name to sort by has no dashes and no double spaces","Home Assistant Core",$app['SortName']);
eq("author and repository",["linuxserver","linuxserver's Repository"],[$app['Author'],$app['RepoName']]);
ok("where its template goes",$app['Path'] === $caPaths['templates-community'] . "/linuxserversRepository/linuxserver-HomeAssistantCore-latest.xml",$app['Path']);
eq("an app without a category","Other:",$apps['nocat']['Category']);
ok("a spotlight app is in that category as well",str_ends_with($apps['spot']['Category'],"spotlight:"));
eq("the date of the spotlight",strtotime("2024-01-15"),$apps['spot']['RecommendedDate']);
eq("the parts of a comment are joined","One  Two  ",$apps['spot']['CAComment']);
eq("CABlacklist blacklists an app",[true,false],[$apps['banned']['Blacklist'],$apps['nocat']['Blacklist']]);
eq("the trend is the change from first to last",[3.0,2.3333],[(float)$apps['trend']['trendDelta'],$apps['trend']['trendAverage']]);
eq("the stricter minimum version counts","7.0.0",$apps['trend']['MinVer']);
eq("spaces around RequiresFile are removed","/tmp/x",$apps['trend']['RequiresFile']);
eq("a language",["Language:",true],[$apps['French']['Category'],$apps['French']['Compatible']]);
eq("a plugin",["Bob","https://x/my.plg"],[$apps['My Plugin']['Author'],$apps['My Plugin']['Repository']]);

eq("the other lists are saved",[[["Cat"=>"Tools:","Des"=>"Tools"]],["bad/image"=>"Unsafe"],["old/image"=>"Old"],["last_updated_timestamp"=>1700000000]],
	array_map("readJsonFile",[$caPaths['categoryList'],$caPaths['extraBlacklist'],$caPaths['extraDeprecated'],$caPaths['lastUpdated-old']]));
ok("the action centre may start",is_file($caPaths['haveTemplates']));
download([$container([])]);
ok("a feed without invalid apps removes that list",! is_file($caPaths['invalidXML_txt']));

// Repositories
download([$container(["trending"=>10]),$container(["Name"=>"two","trending"=>20,"FirstSeen"=>1500000000])],["linuxserver's Repository"=>["bio"=>"hi"]]);
$repository = readJsonFile($caPaths['repositoryList'])["linuxserver's Repository"];
eq("a repository counts its apps, their average trend and its first app",["hi",2,15,1500000000],[$repository['bio'],$repository['downloads'],$repository['trending'],$repository['FirstSeen']]);

$donate = ["linuxserver's Repository"=>["DonateLink"=>"https://repo","DonateText"=>"Repo"]];
$apps = download([$container([]),$container(["Name"=>"own","DonateLink"=>"https://own","DonateText"=>"Own"]),$container(["Name"=>"official","Official"=>true,"DonateLink"=>"https://own"])],$donate);
eq("the donation link: from the repository, the app's own, and none for an official app",["https://repo","https://own",null],[$apps['plex']['DonateLink'],$apps['own']['DonateLink'],$apps['official']['DonateLink']]);

// Branches: each tag is an app of its own that is not shown in lists.
$apps = download([$container(["Overview"=>"text","Branch"=>[
	["Tag"=>"latest","TagDescription"=>"the default"],
	["Tag"=>"beta","TagDescription"=>"Try this","Beta"=>"true"],
	["Tag"=>["nightly","nightly"]],
	["TagDescription"=>"no tag"],
	["Tag"=>"dev"],
]]),$container(["Name"=>"after"])]);
eq("an app with tags, without the default, double and missing tags",["plex","plex:beta","plex:dev","after"],array_keys($apps));
eq("the image of a tag","linuxserver/plex:beta",$apps['plex:beta']['Repository']);
eq("the description of a tag, or else its name",["Try this","dev"],[$apps['plex:beta']['BranchDescription'],$apps['plex:dev']['BranchDescription']]);
eq("a tag can change other fields","true",$apps['plex:beta']['Beta']);
eq("a tag is not shown in lists",[true,false],[$apps['plex']['Displayable'],$apps['plex:beta']['Displayable']]);
eq("the app knows its tags",[$apps['plex:beta']['ID'],$apps['plex:dev']['ID']],$apps['plex']['BranchID']);
eq("IDs are still the place in the list",array_keys($templates),array_column($templates,"ID"));
$apps = download([$container(["Repository"=>"linuxserver/plex:stable","Branch"=>["Tag"=>"stable"]])]);
eq("a single tag that is already the default",["plex"],array_keys($apps));

// The backup server
$good = json_encode(["applist"=>[$container([])],"last_updated_timestamp"=>1,"categories"=>[],"repositories"=>[],"blacklisted"=>[],"deprecated"=>[]]);
foreach (["does not answer"=>false,"sends an error page"=>"<html>","sends an empty list"=>'{"applist":[]}'] as $what => $answer) {
	$downloads = [$primary=>$answer,$backup=>$good];
	$downloaded = [];
	eq("the backup is used when the main server $what",[true,[$primary,$backup],"Backup Server"],[DownloadApplicationFeed(),$downloaded,file_get_contents($caPaths['currentServer'])]);
}
$downloads = [];
$GLOBALS['warnings'] = [];
eq("no server answers",false,DownloadApplicationFeed());
ok("then no server is shown",! is_file($caPaths['currentServer']));

// force_update downloads only when there is a newer feed.
$downloads = [$caPaths['application-feed-last-updated']=>'{"last_updated_timestamp":1}',$primary=>$good];
$GLOBALS['templates'] = [];
$answer = request("force_update");
eq("force_update: the first time","ok",$answer['status']);
ok("force_update: the feed was downloaded",in_array($primary,$downloaded));
$downloaded = [];
request("force_update");
eq("force_update: not again for the same feed",[$caPaths['application-feed-last-updated']],$downloaded);
$downloads[$caPaths['application-feed-last-updated']] = '{"last_updated_timestamp":2}';
$downloaded = [];
request("force_update");
ok("force_update: a newer feed is downloaded",in_array($primary,$downloaded));
$downloads = [];
boxPlugin("/var/log/plugins/community.applications.plg",["version"=>date("Y.m.d")]);
$answer = request("force_update");
ok("force_update: a failed download is explained",str_contains($answer['data'],"Download of appfeed failed") && ! str_contains($answer['data'],"date and time of your server"));
boxPlugin("/var/log/plugins/community.applications.plg",["version"=>date("Y.m.d",strtotime("+90 days"))]);
dropAttributeCache();
$answer = request("force_update");
ok("force_update: with a wrong clock it says so",str_contains($answer['data'],"date and time of your server"));
eq("force_update: there are no apps then",[],$GLOBALS['templates']);

suite_done();
