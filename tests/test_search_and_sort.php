<?php
/* How CA looks for an app and puts lists in order. */
require_once __DIR__ . "/sandbox.php";

// filterMatch: every word has to be somewhere in the fields.
ok("filterMatch: one word",filterMatch("plex",["Plex Media Server"]));
ok("filterMatch: part of a word",filterMatch("med",["Plex Media Server"]));
ok("filterMatch: all words, in any order",filterMatch("server plex",["Plex Media Server"]));
ok("filterMatch: the words are in different fields",filterMatch("plex linuxserver",["Plex","linuxserver's Repository"]));
ok("filterMatch: a word is missing",! filterMatch("plex emby",["Plex Media Server"]));
ok("filterMatch: one word is enough when it does not have to be exact",filterMatch("plex emby",["Plex Media Server"],false));
ok("filterMatch: no word at all, not exact",! filterMatch("emby jellyfin",["Plex Media Server"],false));
ok("filterMatch: empty fields are skipped",filterMatch("plex",[null,"","Plex"]));
ok("filterMatch: only empty fields",! filterMatch("plex",[null,""]));

// searchArray gives the index, and index 0 is not the same as "not found".
$apps = [["Name"=>"plex"],["Name"=>"emby"],["Name"=>"plex"]];
eq("searchArray: the first one",0,searchArray($apps,"Name","plex"));
eq("searchArray: from an index on",2,searchArray($apps,"Name","plex",1));
eq("searchArray: not found",false,searchArray($apps,"Name","jellyfin"));
eq("searchArray: rows without the key",false,searchArray([["Other"=>"plex"]],"Name","plex"));
eq("searchArray: an empty list",false,searchArray([],"Name","plex"));
eq("searchArray: not a list",false,searchArray(null,"Name","plex"));
eq("searchArray: a list with missing indexes",7,searchArray([2=>["Name"=>"a"],7=>["Name"=>"b"]],"Name","b"));
noWarnings("searching gives no PHP warnings");

/** The names in the order that mySort gives. */
function sorted(array $apps, string $by, string $direction = "Up"): string {
	$GLOBALS['sortOrder'] = ["sortBy"=>$by,"sortDir"=>$direction];
	usort($apps,"mySort");
	return implode(" ",array_column($apps,"Name"));
}
$apps = [
	["Name"=>"b","SortName"=>"Beta","downloads"=>900,"trendDelta"=>-0.5,"FirstSeen"=>1700000000],
	["Name"=>"c","SortName"=>"charlie","downloads"=>10000,"trendDelta"=>2.5,"FirstSeen"=>1500000000],
	["Name"=>"a","SortName"=>"alpha","downloads"=>50,"trendDelta"=>0.25,"FirstSeen"=>1600000000],
];
eq("mySort: by name, case does not matter","a b c",sorted($apps,"Name"));
eq("mySort: by name, down","c b a",sorted($apps,"Name","Down"));
eq("mySort: downloads are numbers, not text","a b c",sorted($apps,"downloads"));
eq("mySort: most downloads first","c b a",sorted($apps,"downloads","Down"));
eq("mySort: trends below zero","c a b",sorted($apps,"trendDelta","Down"));
eq("mySort: newest first","b a c",sorted($apps,"FirstSeen","Down"));
eq("mySort: two equal apps",0,mySort($apps[0],$apps[0]));
noWarnings("sorting gives no PHP warnings");

$caSettings['favourite'] = "Mine";
$apps = [["RepoName"=>"A","Repo"=>"A"],["RepoName"=>"B","Repo"=>"B"],["RepoName"=>"Mine","Repo"=>"Mine"],["RepoName"=>"C","Repo"=>"C"]];
usort($apps,"repositorySort");
eq("repositorySort: the favourite is first, the others stay in order",["Mine","A","B","C"],array_column($apps,"RepoName"));
shuffle($apps);
usort($apps,"favouriteSort");
eq("favouriteSort: the favourite is first","Mine",$apps[0]['Repo']);

suite_done();
