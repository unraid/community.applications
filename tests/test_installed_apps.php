<?php
/* The lists of installed and previously installed apps, the action centre, and uninstalling. */
require_once __DIR__ . "/sandbox.php";

/** Save a template the way dockerMan does. */
function userTemplate(string $name, string $repository, string $more = ""): string {
	return boxFile("/boot/config/plugins/dockerMan/templates-user/my-$name.xml","<Container><Name>$name</Name><Repository>$repository</Repository><Overview>my $name</Overview>$more</Container>");
}
/** The names in the list that a menu item shows. */
function menu(string $installed, string $filter = ""): array {
	clearstatcache();
	dropAttributeCache();
	$GLOBALS['answer'] = request("previous_apps",["installed"=>$installed,"filter"=>$filter]);
	return savedNames("community-templates-displayed");
}
$caSettings['dockerRunning'] = true;
$plugin = fn($name,$more = []) => app($more + ["Name"=>$name,"Plugin"=>true,"PluginURL"=>"https://x/$name.plg","Repository"=>"https://x/$name.plg","pluginVersion"=>"2025.01.01"]);
feed(
	app(["Name"=>"Plex","Repository"=>"linuxserver/plex","Overview"=>"from the feed"]),
	app(["Name"=>"Sonarr","Repository"=>"linuxserver/sonarr","TemplateURL"=>"https://t/sonarr.xml"]),
	app(["Name"=>"Bad","Repository"=>"bad/image","Blacklist"=>true]),
	$plugin("tips"),$plugin("removed"),$plugin("never"),
	app(["Name"=>"French","Language"=>"French","LanguagePack"=>"fr_FR","LanguageURL"=>"https://x/fr","Version"=>"2025.01.01"]),
);
$plex = userTemplate("my-plex","linuxserver/plex");
userTemplate("Sonarr","linuxserver/sonarr","<TemplateURL>https://t/sonarr.xml</TemplateURL>");
userTemplate("Bad","bad/image");
userTemplate("custom","me/custom");
writeJsonFile($caPaths['info'],[["Name"=>"my-plex","Image"=>"linuxserver/plex:latest"],["Name"=>"custom","Image"=>"me/custom:latest"]]);
boxPlugin("/var/log/plugins/tips.plg",["version"=>"2025.01.01","pluginURL"=>"https://x/tips.plg"]);
boxPlugin("/boot/config/plugins-removed/removed.plg",["version"=>"2025.01.01","pluginURL"=>"https://x/removed.plg"]);
mkdir($caPaths['languageInstalled'] . "fr_FR");
boxFile("/boot/config/plugins/lang-fr_FR.xml","<Language><Version>2025.01.01</Version><Name>French</Name></Language>");

eq("installed apps: containers, plugins and languages",["custom","French","my-plex","tips"],menu("true"));
$app = readJsonFile($caPaths['community-templates-displayed'])['community'][2];
eq("an installed container has its own name and text",["my-plex","my my-plex",$plex,true],[$app['Name'],$app['Overview'],$app['InstallPath'],$app['Uninstall']]);
eq("and the ID of the app in the feed",0,$app['ID']);
eq("only containers",["custom","my-plex"],menu("true","docker"));
eq("only plugins and languages",["French","tips"],menu("true","plugins"));

eq("previous apps: not installed now, without the blacklisted one",["removed","Sonarr"],menu("false"));
$app = readJsonFile($caPaths['community-templates-displayed'])['community'][1];
eq("a previous app can be removed from the list",[true,"my Sonarr"],[$app['Removable'],$app['Overview']]);
eq("previous containers",["Sonarr"],menu("false","docker"));
eq("previous plugins",["removed"],menu("false","plugins"));
boxFile("/boot/config/plugins/removed.plg");
eq("a plugin that was installed again is not a previous app",[],menu("false","plugins"));

// The action centre shows what needs attention.
eq("action centre: nothing to do",[],menu("action"));
ok("action centre: then it closes",str_contains($answer['script'],"actionCentre"));
touch($caPaths['haveTemplates']);
eq("the menu item stays hidden",["status"=>"noaction"],request("enableActionCentre"));
boxPlugin("/tmp/plugins/tips.plg",["version"=>"2025.03.01"]);
eq("action centre: a plugin has an update",["tips"],menu("action"));
eq("one update is counted",1,$answer['updateCount']);
eq("the menu item is shown",["status"=>"action"],request("enableActionCentre"));
unlink(box("/tmp/plugins/tips.plg"));
boxFile("/tmp/plugins/lang-fr_FR.xml","<Language><Version>2025.02.01</Version><Name>French</Name></Language>");
eq("action centre: a language has an update",["French"],menu("action"));
unlink(box("/tmp/plugins/lang-fr_FR.xml"));

boxFile("/var/run/dockerd.pid","123");
mkdir(box("/proc/123"),0777,true);
boxFile("/var/lib/docker/unraid-update-status.json",json_encode(["linuxserver/plex:latest"=>["status"=>"false"],"me/custom:latest"=>["status"=>"true"]]));
eq("action centre: a container has an update",["my-plex"],menu("action"));
unlink(box("/var/run/dockerd.pid"));
$caSettings['dockerRunning'] = false;
eq("Docker is off: only plugins and languages",["French","tips"],menu("true"));

// Uninstall a container
$DockerClient = new class {
	public array $calls = [];
	public array $containers = [["Name"=>"other","Running"=>true,"Id"=>"id1","ImageId"=>"image1"],["Name"=>"my-plex","Running"=>true,"Id"=>"id2","ImageId"=>"image2"]];
	function getDockerContainers() { return $this->containers; }
	function __call($name,$arguments) { $this->calls[] = "$name " . implode(" ",$arguments); }
};
boxFile("/usr/bin/docker","#!/bin/sh\n");
chmod(box("/usr/bin/docker"),0755);
request("uninstall_docker",["application"=>$plex]);
eq("a running container is stopped, then removed with its image",["stopContainer id2","removeContainer my-plex id2","removeImage image2"],$DockerClient->calls);
$DockerClient->calls = [];
$DockerClient->containers[1]['Running'] = false;
request("uninstall_docker",["application"=>$plex]);
eq("a stopped container is not stopped again",["removeContainer my-plex id2","removeImage image2"],$DockerClient->calls);

// The list of containers is read from Docker once and then kept.
$caSettings['dockerRunning'] = true;
$DockerTemplates = new class { function getAllInfo(...$options) { return ["my-plex"=>["running"=>true,"url"=>"http://x","template"=>"/t.xml"]]; } };
@unlink($caPaths['info']);
$info = getAllInfo();
eq("the list has the address and template of a container",[true,"http://x",null,"/t.xml"],[$info[1]['running'],$info[1]['url'],$info[1]['TSurl'],$info[1]['template']]);
$DockerClient->containers = [];
eq("the list is kept",["other","my-plex"],array_column(getAllInfo(),"Name"));
eq("until it is asked for again",[],getAllInfo(true));

// After an update, the update flag of a plugin in the list is checked again.
writeJsonFile($caPaths['community-templates-displayed'],["community"=>[$plugin("tips",["UpdateAvailable"=>true]),$plugin("other",["UpdateAvailable"=>true])]]);
request("updatePLGstatus",["filename"=>"tips.plg"]);
eq("only for that plugin",[false,true],array_column(readJsonFile($caPaths['community-templates-displayed'])['community'],"UpdateAvailable"));

// The support link of an installed plugin comes from the feed.
$plg = boxPlugin("/boot/config/plugins/tips.plg",["name"=>"tips","version"=>"1","pluginURL"=>"https://x/tips.plg","support"=>"https://old"]);
$same = boxPlugin("/boot/config/plugins/same.plg",["name"=>"same","pluginURL"=>"https://raw.github.com/a/same.plg"]);
$own = boxPlugin("/boot/config/plugins/own.plg",["name"=>"own","pluginURL"=>"https://x/own.plg","support"=>"https://mine"]);
$before = file_get_contents($own);
updatePluginSupport([$plugin("tips",["Support"=>"https://new"]),$plugin("same",["PluginURL"=>"https://raw.githubusercontent.com/a/same.plg","Support"=>"https://same"])]);
eq("the link is replaced","https://new",(string)simplexml_load_file($plg)['support']);
eq("the rest of the plugin file stays",["tips","1","https://x/tips.plg"],array_map(fn($a) => (string)simplexml_load_file($plg)[$a],["name","version","pluginURL"]));
eq("a plugin with the old GitHub address is found as well","https://same",(string)simplexml_load_file($same)['support']);
eq("a plugin that is not in the feed is not changed",$before,file_get_contents($own));

// Uninstall a container
$DockerClient = new class {
	public array $calls = [];
	function getDockerContainers() { return [["Name"=>"mariadb","Running"=>false,"Id"=>"id-mariadb","ImageId"=>"image-mariadb"],["Name"=>"plex","Running"=>false,"Id"=>"id-plex","ImageId"=>"image-plex"]]; }
	function __call($name,$arguments) { $this->calls[] = "$name " . implode(" ",$arguments); }
};
writeJsonFile($caPaths['info'],[["Name"=>"gone"]]);
$answer = request("uninstall_docker",["application"=>userTemplate("gone","someone/gone")]);
eq("a container that is already gone: no other container is removed",[],$DockerClient->calls);
eq("it is uninstalled, as asked","Uninstalled",$answer['status']);
ok("the list of containers is read again",! is_file($caPaths['info']));
$DockerClient = new class {
	public array $calls = [];
	function getDockerContainers() { return [["Name"=>"1e1","Running"=>false,"Id"=>"id","ImageId"=>"image"]]; }
	function __call($name,$arguments) { $this->calls[] = $name; }
};
request("uninstall_docker",["application"=>userTemplate("10","someone/ten")]);
eq("a name that is the same number is another container",[],$DockerClient->calls);

suite_done();
