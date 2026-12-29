<?php
/* The smaller requests that the page sends to exec.php: pins, favourite, sort order, removing
   apps, plugins waiting to install, categories, autocomplete and Docker Hub. */
require_once __DIR__ . "/sandbox.php";

// Pins
eq("nothing is pinned at first",["status"=>false],request("areAppsPinned"));
eq("pin an app",["status"=>true],request("pinApp",["repository"=>"someone/plex","name"=>"Plex"]));
eq("something is pinned now",["status"=>true],request("areAppsPinned"));
request("pinApp",["repository"=>"library/nginx","name"=>"nginx"]);
request("pinApp",["repository"=>"someone/hidden","name"=>"Hidden"]);
feed(
	app(["Name"=>"Copy","Repository"=>"someone/plex"]),
	app(["Name"=>"Plex","Repository"=>"someone/plex","Blacklist"=>true]),
	app(["Name"=>"Plex","Repository"=>"someone/plex","Overview"=>"the good one"]),
	app(["Name"=>"nginx","Repository"=>"nginx"]),
	app(["Name"=>"Hidden","Repository"=>"someone/hidden","Compatible"=>false]),
);
request("pinnedApps");
eq("the pinned apps, without the incompatible one",["nginx","Plex"],savedNames("community-templates-displayed"));
eq("not the blacklisted app of the same name","the good one",readJsonFile($caPaths['community-templates-displayed'])['community'][1]['Overview']);
request("pinApp",["repository"=>"someone/plex","name"=>"Plex"]);
request("pinApp",["repository"=>"someone/hidden","name"=>"Hidden"]);
eq("pinning again unpins",["status"=>false],request("pinApp",["repository"=>"library/nginx","name"=>"nginx"]));
eq("without pins the menu item is turned off",true,str_contains(request("pinnedApps")['script'],"addClass('caMenuDisabled')"));

// Favourite
eq("no favourite",["favourite"=>""],request("getFavourite"));
eq("set the favourite","Bob's Repository",request("toggleFavourite",["repository"=>"Bob&#39;s Repository"])['fav']);
eq("it is saved in the settings","Bob's Repository",parse_ini_file($caPaths['pluginSettings'])['favourite']);
eq("get the favourite",["favourite"=>"Bob's Repository"],request("getFavourite"));
eq("another favourite replaces it","Other",request("toggleFavourite",["repository"=>"Other"])['fav']);
eq("the same one again removes it","",request("toggleFavourite",["repository"=>"Other"])['fav']);

// Sort order
$list = ["community"=>[app(["Name"=>"b","downloads"=>5]),app(["Name"=>"a","downloads"=>9])]];
$lists = ["community-templates-displayed","community-templates-allSearchResults","community-templates-catSearchResults"];
foreach ($lists as $name) writeJsonFile($caPaths[$name],$list);
writeJsonFile($caPaths['repositoriesDisplayed'],["community"=>[["Name"=>"x","downloads"=>1,"bio"=>null],["Name"=>"y","downloads"=>5,"bio"=>null],["Name"=>"z","downloads"=>0,"bio"=>"hi"]]]);
request("changeSortOrder",["sortOrder"=>["sortBy"=>"downloads","sortDir"=>"Down"]]);
foreach ($lists as $name) eq("the new sort order applies to $name",["a","b"],savedNames($name));
eq("repositories with a profile stay above the others",["z","y","x"],savedNames("repositoriesDisplayed"));
eq("the sort order is remembered",["sortBy"=>"downloads","sortDir"=>"Down"],request("getSortOrder"));
eq("and saved",["sortBy"=>"downloads","sortDir"=>"Down"],readJsonFile($caPaths['sortOrder']));
request("defaultSortOrder");
eq("back to the default",["sortBy"=>"Name","sortDir"=>"Up"],readJsonFile($caPaths['sortOrder']));

// Removing previous apps deletes files, so only files in /boot/config may go.
$inside = boxFile("/boot/config/plugins-removed/old.plg");
$template = boxFile("/boot/config/templates-user/my-old.xml");
$settings = boxFile("/boot/config/ident.cfg");
$outside = boxFile("/etc/other.xml");
foreach ([$inside,$template,$settings,$outside,dirname($inside) . "/../../../etc/other.xml",""] as $file) request("remove_application",["application"=>$file]);
clearstatcache();
eq("one app: a .plg and an .xml in /boot/config are deleted",[false,false],[is_file($inside),is_file($template)]);
eq("one app: another type of file, or one outside of it, is not",[true,true],[is_file($settings),is_file($outside)]);
$one = boxFile("/boot/config/templates-user/one.xml");
$two = boxFile("/boot/config/templates-user/two.xml");
eq("several apps are deleted",["status"=>"ok"],request("remove_multiApplications",["apps"=>[$one,$two]]));
clearstatcache();
eq("they are gone",[false,false],[is_file($one),is_file($two)]);
ok("several apps: a file outside of /boot/config is refused",isset(request("remove_multiApplications",["apps"=>[$outside]])['error']));
ok("several apps: also with .. in the name",isset(request("remove_multiApplications",["apps"=>[box("/boot/config") . "/../../etc/other.xml"]])['error']));
symlink($outside,box("/boot/config/link.xml"));
ok("several apps: also through a link",isset(request("remove_multiApplications",["apps"=>[box("/boot/config/link.xml")]])['error']));
ok("that file is still there",is_file($outside));
ok("several apps: an empty list is an error",isset(request("remove_multiApplications",["apps"=>[]])['error']));

// Plugins that wait to be installed
eq("no plugin is being installed",["inProgress"=>""],request("checkPluginInProgress"));
request("saveMultiPluginPending",["plugin"=>"https://x/one.plg*"]);
eq("one plugin is not saved as waiting",["inProgress"=>""],request("checkPluginInProgress"));
request("saveMultiPluginPending",["plugin"=>"https://x/one.plg*https://x/two.plg*"]);
eq("two plugins are",["one.plg","two.plg"],array_map("basename",glob($caPaths['pluginPending'] . "*")));
eq("a plugin is being installed",["inProgress"=>"true"],request("checkPluginInProgress"));
request("clearPluginInstallFlag");
eq("clear them",["inProgress"=>""],request("checkPluginInProgress"));

eq("requirements: none",["met"=>true],request("checkRequirements"));
eq("requirements: the file is there",["met"=>true],request("checkRequirements",["requires"=>$outside]));
eq("requirements: the file is not there",["met"=>""],request("checkRequirements",["requires"=>box("/etc/none")]));

request("dismiss_warning");
request("dismiss_plugin_warning");
ok("dismissed warnings are saved on the flash drive",is_file($caPaths['warningAccepted']) && is_file($caPaths['pluginWarning']));

touch($caPaths['startupDisplayed']);
eq("the home page is shown",["status"=>true],request("onStartupScreen"));
request("clearStartUpDisplayed");
clearstatcache();
eq("the home page is not shown",["status"=>false],request("onStartupScreen"));

// Language
mkdir($caPaths['languageInstalled'] . "fr_FR");
boxFile("/boot/config/plugins/dynamix/dynamix.cfg","[display]\ntheme=\"black\"\nlocale=\"\"\n[notify]\nentity=\"1\"\n");
eq("switch to an installed language",["status"=>"ok"],request("switchLanguage",["language"=>"fr_FR"]));
eq("it is saved, with the other settings",["display"=>["theme"=>"black","locale"=>"fr_FR"],"notify"=>["entity"=>"1"]],parse_ini_file($caPaths['dynamixSettings'],true));
ok("a language that is not installed is an error",isset(request("switchLanguage",["language"=>"xx_XX"])['error']));
request("switchLanguage",["language"=>"en_US"]);
eq("English is saved as no language","",parse_ini_file($caPaths['dynamixSettings'],true)['display']['locale']);

// Menu
writeJsonFile($caPaths['categoryList'],[["Des"=>"Tools","Cat"=>"Tools:"],["Des"=>"Backup","Cat"=>"Backup:","Sub"=>[["Des"=>"Cloud","Cat"=>"Backup:Cloud"]]]]);
$menu = request("get_categories")['categories'];
preg_match_all("/data-category='([^']*)'/",$menu,$found);
eq("the menu is in order of name, with subcategories under their category",["Backup:","Backup:Cloud","Language:","Tools:"],$found[1]);
feed(app(["Name"=>"mine","Private"=>true]));
ok("the menu has private apps when there are any",str_contains(request("get_categories")['categories'],"data-category='PRIVATE'"));
unlink($caPaths['categoryList']);
ok("no categories yet",str_contains(request("get_categories")['categories'],"N/A"));

// Autocomplete
writeJsonFile($caPaths['categoryList'],[["Des"=>"Tools","Cat"=>"Tools:"]]);
feed(
	app(["Name"=>"Dynamix System Temp","Repo"=>"Bergware's Repository","Author"=>"Bergware"]),
	app(["Name"=>"CA Backup","ExtraSearchTerms"=>"Restore appdata%20copy"]),
	app(["Name"=>"binhex sonarr"]),
	app(["Name"=>"BadApp","Blacklist"=>true]),
	app(["Name"=>"OldApp","Deprecated"=>true]),
	app(["Name"=>"French","Language"=>"French","LanguageLocal"=>"Français"]),
);
$words = request("populateAutoComplete")['autocomplete'];
eq("autocomplete: what is suggested",[],array_diff(["Tools","system temp","Bergware's Repository","Bergware","backup","restore","appdata copy","sonarr","french","Français","Language"],$words));
eq("autocomplete: blacklisted and deprecated apps are not",[],array_intersect(["badapp","oldapp"],$words));
eq("autocomplete: nothing is there twice",count($words),count(array_unique($words)));

// Tags
feed(
	app(["Name"=>"Plex","Path"=>"/p/plex.xml","BranchID"=>[1],"BranchDefault"=>"stable","DefaultTagDescription"=>"Most people want this"]),
	app(["Name"=>"Plex","Path"=>"/p/1.xml","BranchName"=>"beta","BranchDescription"=>"Try this"]),
	app(["Name"=>"No tags"]),
);
$tags = request("displayTags",["leadTemplate"=>"0"])['tags'];
foreach ([":stable","Most people want this","data-xml='/p/plex.xml'","data-xml='/p/1.xml'>beta</a>","Try this"] as $part) ok("tags: the list has $part",str_contains($tags,$part));
ok("tags: a second copy of the app",str_contains(request("displayTags",["leadTemplate"=>"0","rename"=>"true"])['tags'],"data-type='second'"));
ok("tags: an app without tags",str_contains(request("displayTags",["leadTemplate"=>"2"])['tags'],"went wrong"));

// The page asks if the feed has CA Next.
eq("CA Next is not in the feed",["available"=>false],request("checkCABeta"));
feed(app(["PluginURL"=>"https://raw.githubusercontent.com/unraid/community.applications/next/plugins/community.applications.plg"]));
eq("CA Next is in the feed",["available"=>true],request("checkCABeta"));

suite_done();
