<?php
/* A hyphen in a search counts as a space. */
require_once __DIR__ . "/lib.php";
require_once __DIR__ . "/load_functions.php";
function tr($text) { return $text; }
function debug($message) {}
function readJsonFile($file) { return []; }
define("CA_PATHS",["pinnedV2"=>""]);
caTestLoadFunctions("include/helpers.php",["endsWith","searchText","filterMatch","mySort","caPinKey","caPinnedApps"]);
require_once dirname(__DIR__) . "/source/community.applications/usr/local/emhttp/plugins/community.applications/include/get_content_helpers.php";

foreach (["plex-media-server","plex media server","plex - media","-plex","plex-","Plex--Media"] as $typed)
	foreach (["Plex Media Server","plex-media-server"] as $name)
		ok("'$typed' finds '$name'",filterMatch($typed,[$name]));
ok("every word still has to be there",! filterMatch("plex-emby",["Plex Media Server"]));
ok("only a hyphen finds nothing",! filterMatch("-",["plex-media-server"]));
ok("only a hyphen finds nothing, not exact",! filterMatch("-",["plex-media-server"],false));
ok("an empty search finds nothing",! filterMatch("",["Plex"]));
ok("an image name",filterMatch("example/my-app",["example/my-app:latest"]));
ok("empty fields are skipped",filterMatch("my-app",[null,"","My App"]));

function caFavouriteRepos(): array { return $GLOBALS['favourites'] ?? []; }
$bucket = function(string $name, string $typed): string {
	$found = [];
	$template = ["Name"=>$name,"SortName"=>str_replace("-"," ",$name),"Category"=>"Tools:","RepoName"=>"A's Repository","Repository"=>"a/b"];
	GetContentHelpers::handleFilteredTemplate($template,$typed,$found);
	GetContentHelpers::sortSearchResultsBuckets($found,$typed);
	return implode(",",array_keys(array_filter($found)));
};
foreach (["my-app","my app","My-App"] as $typed)
	eq("'$typed' is the exact name of my-app","fullNameHit",$bucket("my-app",$typed));
eq("part of a name is not the exact name","nameHit",$bucket("my-app-tools","my-app"));

suite_done();
