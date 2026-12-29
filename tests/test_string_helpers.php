<?php
/* The small text and array helpers in helpers.php that the rest of CA is built on. */
require_once __DIR__ . "/sandbox.php";

// startsWith ignores case, takes a list, and never fails on a value that is not text.
ok("startsWith: the text starts with it",startsWith("linuxserver/plex","linuxserver/"));
ok("startsWith: case does not matter",startsWith("LinuxServer/plex","linuxserver"));
ok("startsWith: it is in the text, but not at the start",! startsWith("docker/linuxserver","linuxserver"));
ok("startsWith: longer than the text",! startsWith("ca","ca docker"));
ok("startsWith: an empty search text always matches",startsWith("plex",""));
ok("startsWith: one of a list matches",startsWith("library/nginx",["registry.hub.docker.com/library/","library/"]));
ok("startsWith: none of a list matches",! startsWith("someone/nginx",["registry.hub.docker.com/library/","library/"]));
ok("startsWith: an empty list matches nothing",! startsWith("nginx",[]));
ok("startsWith: null is not a text",! startsWith(null,"a") && ! startsWith("a",null));

// endsWith does look at case.
ok("endsWith: the text ends with it",endsWith("Someone's Repository"," Repository"));
ok("endsWith: case matters",! endsWith("Someone's repository"," Repository"));
ok("endsWith: it is in the text, but not at the end",! endsWith("a Repository b"," Repository"));
ok("endsWith: an empty search text always matches",endsWith("plex",""));
ok("endsWith: one of a list matches",endsWith("app.plg",[".xml",".plg"]));
ok("endsWith: none of a list matches",! endsWith("app.txt",[".xml",".plg"]));

eq("first_str_replace: only the first one is replaced","X-b-a",first_str_replace("a-b-a","a","X"));
eq("first_str_replace: nothing to replace","abc",first_str_replace("abc","z","X"));
eq("last_str_replace: only the last one is replaced","a-b-X",last_str_replace("a-b-a","a","X"));
eq("last_str_replace: nothing to replace","abc",last_str_replace("abc","z","X"));

eq("alphaNumeric: only letters and digits are left","LinuxserversRepository2",alphaNumeric("Linuxserver's Repository #2"));
eq("alphaNumeric: null gives an empty text","",alphaNumeric(null));

eq("ca_explode: two parts",["10.0.0.1","80"],ca_explode(":","10.0.0.1:80"));
eq("ca_explode: a missing part is empty",["10.0.0.1",""],ca_explode(":","10.0.0.1"));
eq("ca_explode: the rest stays in the last part",["a","b:c"],ca_explode(":","a:b:c"));
eq("ca_explode: three parts",["a","b",""],ca_explode(":","a:b",3));
eq("plain: the brackets of an IPv6 address are removed","::1",plain("[::1]"));

ok("validURL: a web address",validURL("https://unraid.net/apps") === "https://unraid.net/apps");
ok("validURL: text",validURL("not a url") === false);
ok("validURL: an address without http",validURL("unraid.net") === false);
ok("validURL: empty",validURL("") === false);

eq("arrayEntriesToObject: every entry becomes a key",["one"=>true,"two"=>true],arrayEntriesToObject(["one","two"]));
eq("arrayEntriesToObject: with another value",["one"=>0],arrayEntriesToObject(["one"],0));
eq("arrayEntriesToObject: null gives an empty list",[],arrayEntriesToObject(null));

$_POST = ["filter"=>"home%20assistant","empty"=>"","list"=>["a","b"]];
eq("getPost: the value is decoded","home assistant",getPost("filter","none"));
eq("getPost: an empty value is not the default","",getPost("empty","none"));
eq("getPost: a missing value gives the default","none",getPost("missing","none"));
eq("getPostArray: the list as it was sent",["a","b"],getPostArray("list"));

eq("var_dump_ret: returns the text and prints nothing","int(5)\n",var_dump_ret(5));

$_SERVER['HTTP_USER_AGENT'] = "Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148";
ok("isMobile: an iPhone",(bool)isMobile());
$_SERVER['HTTP_USER_AGENT'] = "Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36";
ok("isMobile: an Android phone",(bool)isMobile());
$_SERVER['HTTP_USER_AGENT'] = "Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0";
ok("isMobile: a desktop browser",! isMobile());

// The memory limit is raised to 512M, and never lowered.
foreach (["128M"=>"512M","262144K"=>"512M","511M"=>"512M","512M"=>"512M","1G"=>"1G","1024M"=>"1024M","-1"=>"-1"] as $limit => $expected) {
	ini_set("memory_limit",(string)$limit);
	raiseMemoryLimit();
	eq("raiseMemoryLimit: $limit becomes $expected",$expected,ini_get("memory_limit"));
}
ini_set("memory_limit","512M");

noWarnings("no PHP warnings");
suite_done();
