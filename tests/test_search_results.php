<?php
/* get_content makes the list of apps for a category or a search. */
require_once __DIR__ . "/sandbox.php";

feed(
	app(["Name"=>"Plex","Category"=>"MediaServer:Video","Overview"=>"streams movies"]),
	app(["Name"=>"Plex Tools","Category"=>"Tools:"]),
	app(["Name"=>"Another Plex","Category"=>"MediaServer:Video","Repository"=>"library/plex","Official"=>true]),
	app(["Name"=>"Tautulli","Category"=>"Tools:","Overview"=>"statistics for plex"]),
	app(["Name"=>"Extra","Category"=>"Tools:","ExtraSearchTerms"=>"plexlike other"]),
	app(["Name"=>"Plex Mine","Category"=>"MediaServer:Video","RepoName"=>"Mine's Repository","Repo"=>"Mine's Repository"]),
	app(["Name"=>"Plex Old","Category"=>"MediaServer:Video","Deprecated"=>true]),
	app(["Name"=>"Plex Bad","Category"=>"MediaServer:Video","Blacklist"=>true]),
	app(["Name"=>"Plex Future","Category"=>"MediaServer:Video","Compatible"=>false]),
	app(["Name"=>"Plex Tag","Category"=>"MediaServer:Video","Displayable"=>false]),
	app(["Name"=>"Plex Private","Category"=>"Tools:","Private"=>true]),
	app(["Name"=>"French","Category"=>"Language:","Language"=>"French","LanguageLocal"=>"Français","LanguagePack"=>"fr_FR"]),
);

/** Search the way the search box does, and return the names of the apps in order. */
function search(string $filter, array $post = []): array {
	request("get_content",["filter"=>rawurlencode($filter)] + $post);
	return savedNames("community-templates-catSearchResults");
}
/** Open a category. */
function category(string $category, array $post = []): array {
	request("get_content",["category"=>$category] + $post);
	return savedNames("community-templates-displayed");
}

eq("the best results are first: official, the exact name, the name, then other text",["Another Plex","Plex","Plex Mine","Plex Private","Plex Tools","Tautulli","Extra"],search("plex"));
eq("two words both have to be there, in the name first, then in any other text. One is enough for the extra search terms",["Plex Tools","Tautulli","Extra"],search("plex tools"));
eq("the overview is searched as well",["Plex"],search("movies"));
eq("so is the category",["Another Plex","Plex","Plex Mine"],search("video"));
eq("the local name of a language",["French"],search("Français"));
eq("an image name with a slash",["Another Plex"],search("library/plex"));
eq("nothing found",[],search("jellyfin"));
eq("a search for a repository shows only its apps",["Plex Mine"],search("Mine's Repository"));

$caSettings['favourite'] = "Mine's Repository";
$found = search("plex");
ok("apps of the favourite repository are above apps that only mention the word",array_search("Plex Mine",$found) < array_search("Tautulli",$found));
$caSettings['favourite'] = "";

search("plex");
eq("a category within a search",["Another Plex","Plex","Plex Mine"],search("plex",["category"=>"MediaServer:"]));
eq("the search itself is kept, for the next category",7,count(savedNames("community-templates-allSearchResults")));

eq("a category in order of name",["Another Plex","Plex","Plex Mine"],category("MediaServer:"));
eq("a subcategory",["Another Plex","Plex","Plex Mine"],category("MediaServer:Video"));
$sortOrder = ["sortBy"=>"Name","sortDir"=>"Down"];
eq("the other way around",["Plex Mine","Plex","Another Plex"],category("MediaServer:"));
$sortOrder = ["sortBy"=>"Name","sortDir"=>"Up"];
ok("opening a category removes the results of a search",! is_file($caPaths['community-templates-catSearchResults']));

eq("all apps",["Another Plex","Extra","French","Plex","Plex Mine","Plex Private","Plex Tools","Tautulli"],category(""));
$caSettings['hideDeprecated'] = "false";
ok("deprecated apps are shown when that is set",in_array("Plex Old",category("")));
$caSettings['hideDeprecated'] = "true";
$caSettings['hideIncompatible'] = "false";
ok("incompatible apps are shown when that is set",in_array("Plex Future",category("")));
$caSettings['hideIncompatible'] = "true";

eq("the list of blacklisted apps",["Plex Bad"],category("BLACKLIST"));
eq("the list of deprecated apps",["Plex Old"],category("DEPRECATED"));
eq("the list of incompatible apps",["Plex Future"],category("INCOMPATIBLE"));
eq("the list of private apps",["Plex Private"],category("PRIVATE"));
category("BLACKLIST");
ok("these lists say why the apps cannot be installed",str_contains(readJsonFile($caPaths['community-templates-displayed'])['community'][0]['NoInstall'],"blacklisted"));

$caSettings['maxPerPage'] = 48;
category("",["mobileDevice"=>"true"]);
eq("a phone gets 12 apps on a page",12,$caSettings['maxPerPage']);
ok("a list without apps says so",str_contains(request("get_content",["filter"=>"jellyfin"])['display'],"No Matching Applications Found"));

// The menu enables the categories that are in the results.
search("plex");
$categories = request("getCategoriesPresent");
sort($categories);
eq("the categories in the results of a search",["All","MediaServer:","MediaServer:Video","Tools:","repos"],$categories);
search("jellyfin");
eq("no results, no categories",[],request("getCategoriesPresent"));

// Leaving a search
feed(app(["Name"=>"Plex","Category"=>"Media:"]),app(["Name"=>"Plex Tools","Category"=>"Tools:"]),app(["Name"=>"Other","Category"=>"Media:"]));
request("get_content",["filter"=>"plex"]);
request("get_content",["category"=>"Media:"]);
clearstatcache();
ok("a category without a search removes the old results",! is_file($caPaths['community-templates-allSearchResults']) && ! is_file($caPaths['community-templates-catSearchResults']));
request("get_content",["category"=>"Media:","filter"=>"plex"]);
eq("text that was not searched for before finds apps in the category",["Plex"],savedNames("community-templates-catSearchResults"));
request("get_content",["filter"=>"plex"]);
request("get_content",["category"=>"Media:","filter"=>"other"]);
eq("and so does another text than that of the last search",["Other"],savedNames("community-templates-catSearchResults"));


// Repositories of the last search
feed(app(["Name"=>"Plex","Category"=>"Media:","RepoName"=>"A's Repository","Repo"=>"A's Repository"]),app(["Name"=>"Emby","RepoName"=>"B's Repository","Repo"=>"B's Repository"]));
writeJsonFile($caPaths['repositoryList'],["A's Repository"=>["icon"=>"a"],"B's Repository"=>["icon"=>"b"]]);
$repositories = function(string $filter) {
	request("get_content",["category"=>"repos","filter"=>$filter]);
	$names = array_column(readJsonFile($GLOBALS['caPaths']['repositoriesDisplayed'])['community'],"RepoName");
	sort($names);
	return $names;
};
request("get_content",["category"=>""]);
eq("all repositories",["A's Repository","B's Repository"],$repositories(""));
request("get_content",["category"=>"Media:"]);
request("get_content",["filter"=>"plex"]);
eq("the repositories of a search",["A's Repository"],$repositories("plex"));
eq("text that was not searched for shows all repositories, not those of the last search or category",["A's Repository","B's Repository"],$repositories("emby"));

// Extra spaces
feed(app(["Name"=>"Plex Tools"]),app(["Name"=>"A Plex Tools Extra"]),app(["Name"=>"Mine","RepoName"=>"Mine's Repository"]));
foreach (["plex tools"=>["Plex Tools","A Plex Tools Extra"],"Mine's Repository"=>["Mine"]] as $text => $expected) {
	foreach ([$text,str_replace(" ","  ",$text)," $text "] as $typed) {
		request("get_content",["filter"=>$typed]);
		eq("search for '$typed'",$expected,savedNames("community-templates-allSearchResults"));
	}
}
request("get_content",["filter"=>"  "]);
eq("only spaces is not a search",3,count(savedNames("community-templates-displayed")));

suite_done();
