<?php
/* The card of an app in a list: its banner, its buttons and what each button does. */
require_once __DIR__ . "/sandbox.php";

/** The text of the banner on the card. */
function banner(array $values): string {
	$card = displayCard(app($values + ["actionsContext"=>[]]));
	return preg_match("~installedCardText ca_center'[^>]*>(.*?)</div>~",$card,$found) ? trim(str_replace("&nbsp;"," ",strip_tags($found[1]))) : "";
}
// Only one banner fits. The order here is the order of importance.
$banners = [
	"UPDATED"          => ["UpdateAvailable"=>true],
	"INSTALLED"        => ["Installed"=>true],
	"Blacklisted"      => ["Blacklist"=>true],
	"Template"         => ["caTemplateExists"=>true],
	"Incompatible"     => ["Compatible"=>false],
	"Deprecated"       => ["Deprecated"=>true],
	"OFFICIAL"         => ["Official"=>true],
	"LIMETECH"         => ["LTOfficial"=>true],
	"BETA"             => ["Beta"=>true],
	"Digitally Signed" => ["Trusted"=>true],
];
$all = [];
foreach (array_reverse($banners) as $text => $values) {
	eq("banner: $text",$text,banner($values));
	$all += $values;
	eq("banner: $text is above everything after it",$text,banner($values + $all));
}
eq("banner: none for a normal app","",banner([]));
eq("banner: not INSTALLED in the action centre","",banner(["Installed"=>true,"actionCentre"=>true]));

// The kind of app
foreach (["appDocker"=>[],"appPlugin"=>["Plugin"=>true],"appLanguage"=>["Language"=>"French"],"appDriver"=>["Plugin"=>true,"Category"=>"Drivers:"]] as $class => $values)
	ok("the icon for $class",str_contains(displayCard(app($values)),"<span class='$class'"));

$card = displayCard(app(["Name"=>"Plex","Category"=>"MediaServer:Video Tools:","Repository"=>"plex","Overview"=>"<script>alert(1)</script>Movies & more"]));
ok("only the first main category is shown",str_contains($card,"<div class='cardCategory'>MediaServer</div>"));
ok("an app without a description says so",str_contains(displayCard(app([])),"No description present"));
ok("no script from a description",! str_contains($card,"<script>alert"));
ok("the description is shown",str_contains($card,"Movies &amp; more"));
ok("an official image is pinned with library/ in front",str_contains($card,"data-pindata='library/plexPlex'"));
ok("the pin is hidden when the app is not pinned",str_contains($card,"style='display:none;'") && ! str_contains(displayCard(app(["Pinned"=>true])),"style='display:none;'"));

// Support button: one link opens directly, more links are a menu.
ok("one support link",str_contains(displayCard(app(["Support"=>"https://forum"])),"data-href='https://forum' data-target='_blank'>Support</div>"));
preg_match("~supportButtonCardContext' id='[^']*' data-context='(.*?)'>~",displayCard(app(["Support"=>"https://forum","Project"=>"https://project","Discord"=>"https://discord"])),$found);
eq("more support links",["Project"=>"https://project","Discord"=>"https://discord","Support Forum"=>"https://forum"],array_column(json_decode($found[1],true),"link","text"));
ok("no support links, no button",! str_contains(displayCard(app([])),"supportButton"));

// Check boxes are for reinstalling previous apps and for updates.
$previous = ["Removable"=>true,"InstallPath"=>"/boot/my-app.xml"];
ok("a previous app can be selected",str_contains(displayCard(app($previous)),"data-type='docker' data-deletepath='/boot/my-app.xml'"));
ok("a selected app stays selected",str_contains(displayCard(app($previous + ["checked"=>"checked"]))," checked>"));
ok("not when it is installed or blacklisted",! str_contains(displayCard(app($previous + ["Installed"=>true])) . displayCard(app($previous + ["Blacklist"=>true])),"ca_multiselect"));
ok("an update in the action centre can be selected",str_contains(displayCard(app(["actionCentre"=>true,"UpdateAvailable"=>true,"Plugin"=>true,"PluginURL"=>"https://x/a.plg"])),"data-name='https://x/a.plg' data-humanName='app' data-type='plugin'"));

$repository = addMissingVars(["RepositoryTemplate"=>true,"RepoName"=>"Bob's Repository","Icon"=>"i.png","Twitter"=>"https://t"]);
$card = displayCard($repository);
ok("a repository has its own kind of card",str_contains($card,"repositoryCard") && str_contains($card,"ca_repoPopup") && str_contains($card,"appRepository"));
ok("a repository shows its short name",str_contains($card,"<div class='ca_applicationName ellipsis'>Bob"));
ok("the favourite repository",str_contains(displayCard(["ca_fav"=>true] + $repository),"favCardBackgroundShow"));

// Docker has no containers, unless a test puts them in the saved list.
$DockerTemplates = new class { function getAllInfo(...$options) { return []; } };
$DockerClient = new class { function getDockerContainers() { return []; } };

/** The menu of the Actions button of an app in a list, as text => action. */
function actions(array $values, array $containers = []): array {
	global $caPaths;
	clearstatcache();
	dropAttributeCache();
	writeJsonFile($caPaths['info'],$containers);
	$html = my_display_apps([app($values)]);
	if ( preg_match("~data-context='([^']*)'>Actions<~",$html,$found) ) {
		$actions = [];
		foreach (json_decode($found[1],true) as $item) {
			if ( isset($item['text']) ) $actions[$item['text']] = $item['action'] ?? null;
		}
		return $actions;
	}
	return preg_match("~actionsButton' [^>]*onclick=(.*?)>Install<~",$html,$found) ? ["Install"=>$found[1]] : [];
}
boxFile("/var/local/emhttp/var.ini","mdState=\"STARTED\"\n");
boxFile("/boot/config/docker.cfg","DOCKER_ENABLED=\"yes\"\n");
eq("Docker is not running: a container has no actions",[],actions(["Path"=>"/p.xml"]));
foreach ([["STARTED","no",1,"Docker is not enabled"],["STARTED","yes",2,"Docker did not start"],["STOPPED","yes",3,"the array is stopped"]] as [$array,$docker,$code,$why]) {
	boxFile("/var/local/emhttp/var.ini","mdState=\"$array\"\n");
	boxFile("/boot/config/docker.cfg","DOCKER_ENABLED=\"$docker\"\n");
	ok("the page gets the reason: $why",str_contains(my_display_apps([app([])]),"addDockerWarning($code);"));
}
boxFile("/var/run/dockerd.pid","123");
mkdir(box("/proc/123"),0777,true);

$app = ["Name"=>"Plex","Repository"=>"linuxserver/plex","Path"=>"/p/plex.xml","Network"=>"bridge","Config"=>[["@attributes"=>["Type"=>"Port","Default"=>"32400"],"value"=>""]]];
eq("install a container, with the ports it uses",["Install"=>"popupInstallXML('/p/plex.xml','default','','[\"32400\"]');"],actions($app));
eq("a container with tags asks which one",["Install"=>"displayTags('7',false,'','[\"32400\"]');"],actions($app + ["BranchID"=>[8],"ID"=>7]));
ok("a comment from the moderator is shown first",str_contains(actions($app + ["ModeratorComment"=>"Be careful"])['Install'],"Be&#32;careful"));
eq("a blacklisted container cannot be installed",[],actions(["Blacklist"=>true] + $app));

$container = ["Name"=>"Plex","Image"=>"linuxserver/plex:latest","running"=>true,"url"=>"http://10.0.0.5:32400","TSurl"=>null,"template"=>boxFile("/boot/my-Plex.xml","<Container/>")];
eq("an installed container",["WebUI","Edit","Uninstall"],array_keys(actions($app,[$container])));
eq("a stopped container has no WebUI",["Edit","Uninstall"],array_keys(actions($app,[["running"=>false] + $container])));
eq("another container of the same image is not this app",["Install"],array_keys(actions($app,[["Name"=>"Other"] + $container])));
boxFile("/var/lib/docker/unraid-update-status.json",json_encode(["linuxserver/plex:latest"=>["status"=>"false"]]));
eq("a container with an update","updateDocker('Plex');",actions($app,[$container])['Update'] ?? null);
$caSettings['defaultReinstall'] = "true";
ok("a second copy, when that is set",str_contains(actions($app,[$container])['Install second instance'] ?? "","'second'"));
$caSettings['defaultReinstall'] = "false";
eq("a previous container",["Reinstall","Remove from Previous Apps"],array_keys(actions($app + ["InstallPath"=>$container['template']])));

$plugin = ["Name"=>"Tips","Plugin"=>true,"PluginURL"=>"https://x/tips.plg","Repository"=>"https://x/tips.plg","pluginVersion"=>"2025.01.01"];
ok("install a plugin",str_starts_with(actions($plugin)['Install'] ?? "","installPlugin('https://x/tips.plg"));
eq("an incompatible plugin cannot be installed",[],actions(["Compatible"=>false] + $plugin));
$pending = boxFile("/tmp/plugins/pluginPending/tips.plg");
eq("a plugin that waits to be installed",["Pending"],array_keys(actions($plugin)));
unlink($pending);
boxPlugin("/var/log/plugins/tips.plg",["version"=>"2025.01.01","pluginURL"=>"https://x/tips.plg","launch"=>"Settings/Tips"]);
boxPlugin("/tmp/plugins/tips.plg",["version"=>"2025.01.01"]);
eq("an installed plugin",["Settings"=>"openNewWindow('/Apps/Settings/Tips');","Uninstall"=>"uninstallApp('/var/log/plugins/tips.plg','Tips');"],str_replace($SANDBOX,"",actions($plugin)));
boxPlugin("/tmp/plugins/tips.plg",["version"=>"2025.02.01"]);
eq("an installed plugin with an update","installPlugin('tips.plg',true,'','');",actions($plugin)['Update'] ?? null);
$caSettings['NoInstalls'] = true;
eq("nothing can be done before the warning is accepted",[[],[]],[actions($plugin),actions($app,[$container])]);
$caSettings['NoInstalls'] = false;

// A page of a list
$apps = array_map(fn($i) => app(["Name"=>"app$i"]),range(1,30));
$count = fn($html) => preg_match_all("~class='ca_holder~",$html);
eq("pages have maxPerPage apps, the last one has the rest",[12,12,6],[$count(my_display_apps($apps,1)),$count(my_display_apps($apps,2)),$count(my_display_apps($apps,3))]);
ok("the second page starts with app 13",preg_match("~data-appname='(\w+)'~",my_display_apps($apps,2),$found) && $found[1] === "app13");
ok("a single result opens its sidebar",str_contains(my_display_apps([app(["Name"=>"Plex","Path"=>"/p.xml"])]),"showSidebarApp('/p.xml','Plex');"));
ok("not on the home page",! str_contains(my_display_apps([app(["homeScreen"=>true])]),"showSidebarApp"));
ok("no apps",str_contains(my_display_apps([]),"No Matching Applications Found"));

suite_done();
