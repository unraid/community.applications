<?php
/* What CA finds out about the installed plugins and languages: version, update available, and
   whether the installed plugin is the one from the feed. */
require_once __DIR__ . "/sandbox.php";
$installed = box("/var/log/plugins/test.plg");
$url = "https://raw.githubusercontent.com/someone/test/master/test.plg";

/** Install version $has, and let the last update check have found $latest. */
function versions(string $has, ?string $latest, array $attributes = []): bool {
	boxPlugin("/var/log/plugins/test.plg",["name"=>"test","version"=>$has]);
	@unlink(box("/tmp/plugins/test.plg"));
	if ( $latest !== null ) boxPlugin("/tmp/plugins/test.plg",["name"=>"test","version"=>$latest] + $attributes);
	dropAttributeCache();
	return checkPluginUpdate("test.plg");
}
eq("update: a newer version was found",true,versions("2025.01.01","2025.02.01"));
eq("update: the same version was found",false,versions("2025.01.01","2025.01.01"));
eq("update: an older version was found",false,versions("2025.02.01","2025.01.01"));
eq("update: a letter after the date is newer",true,versions("2025.01.01","2025.01.01a"));
eq("update: there was no check yet",false,versions("2025.01.01",null));
eq("update: the new version needs a newer Unraid",false,versions("2025.01.01","2025.02.01",["unRAID"=>"7.1.0"]));
eq("update: the new version runs on this Unraid",true,versions("2025.01.01","2025.02.01",["unRAID"=>"7.0.0"]));
eq("update: a full path works as well",true,checkPluginUpdate("/boot/config/plugins/test.plg"));
eq("update: the plugin is not installed",false,checkPluginUpdate("other.plg"));

// ca_plugin keeps the attributes in a file, so that each .plg is read once.
boxPlugin("/var/log/plugins/test.plg",["version"=>"1","pluginURL"=>$url]);
dropAttributeCache();
eq("ca_plugin: reads an attribute","1",ca_plugin("version",$installed));
ok("ca_plugin: saves the attributes",is_file($caPaths['pluginAttributesCache']));
eq("ca_plugin: another attribute of the same file",$url,ca_plugin("pluginURL",$installed));
eq("ca_plugin: an attribute that is not there",false,ca_plugin("support",$installed));
boxPlugin("/var/log/plugins/test.plg",["version"=>"2","pluginURL"=>$url]);
eq("ca_plugin: uses what it saved","1",ca_plugin("version",$installed));
eq("ca_plugin: reads the file when told to","2",ca_plugin("version",$installed,true));
ca_plugin("check",$installed);
ok("ca_plugin: a command such as check drops what it saved",! is_file($caPaths['pluginAttributesCache']));
eq("ca_plugin: and then the new version is read","2",ca_plugin("version",$installed));
eq("ca_plugin: a file that does not exist",false,ca_plugin("version",box("/var/log/plugins/none.plg")));
boxFile("/var/log/plugins/broken.plg","<PLUGIN");
eq("ca_plugin: a broken file",false,ca_plugin("version",box("/var/log/plugins/broken.plg")));
file_put_contents($caPaths['pluginAttributesCache'],"broken");
eq("ca_plugin: broken saved attributes are read again","2",ca_plugin("version",$installed));

eq("installed: the same address",true,checkInstalledPlugin(["PluginURL"=>$url]));
eq("installed: case does not matter",true,checkInstalledPlugin(["PluginURL"=>str_replace("someone","SomeOne",$url)]));
eq("installed: a fork with the same file name is another plugin",false,checkInstalledPlugin(["PluginURL"=>str_replace("someone","fork",$url)]));
eq("installed: not installed",false,checkInstalledPlugin(["PluginURL"=>"https://x/none.plg"]));
eq("installed: hidden from CA",false,checkInstalledPlugin(["PluginURL"=>$url,"hideFromCA"=>true]));

eq("Tailscale is not installed",false,isTailScaleInstalled());
$plugin = boxFile("/var/log/plugins/tailscale.plg");
clearstatcache();
eq("Tailscale is installed",true,isTailScaleInstalled());
unlink($plugin);
boxFile("/var/log/plugins/tailscale-preview.plg");
clearstatcache();
eq("the Tailscale preview is installed",true,isTailScaleInstalled());

// The clock of the server is wrong when CA itself is from the future.
$dates = ["today"=>true,"-2 years"=>true,"+20 days"=>true,"+40 days"=>false];
foreach ($dates as $when => $expected) {
	boxPlugin("/var/log/plugins/community.applications.plg",["version"=>date("Y.m.d",strtotime($when)) . "a"]);
	eq("server date with a CA version of $when",$expected,checkServerDate());
}
unlink(box("/var/log/plugins/community.applications.plg"));
eq("server date without a CA version",true,checkServerDate());

/** Install a language pack, and let Unraid's own check have found $latest. */
function language(string $has, ?string $latest = null): void {
	boxFile("/boot/config/plugins/lang-fr_FR.xml","<Language><Version>$has</Version><Name>French</Name></Language>");
	@unlink(box("/tmp/plugins/lang-fr_FR.xml"));
	if ( $latest !== null ) boxFile("/tmp/plugins/lang-fr_FR.xml","<Language><Version>$latest</Version><Name>French</Name></Language>");
}
$feedHas = fn($version) => ["LanguageURL"=>"https://x/fr.zip","LanguagePack"=>"fr_FR","Version"=>$version];
eq("language: not installed",false,languageCheck($feedHas("2025.02.01")));
language("2025.01.01");
eq("language: the feed has a newer one",true,languageCheck($feedHas("2025.02.01")));
eq("language: it is up to date",false,languageCheck($feedHas("2025.01.01")));
language("2025.01.01","2025.03.01");
eq("language: Unraid found a newer one before the feed did",true,languageCheck($feedHas("2025.01.01")));
eq("language: English has no download",false,languageCheck(["LanguageURL"=>null]));

// getPortsInUse reads the output of lsof.
boxFile("/bin/lsof","#!/bin/sh\ncat <<'END'\nCOMMAND PID USER FD TYPE DEVICE SIZE/OFF NODE NAME\nnginx 1 root 5u IPv4 1 0t0 TCP *:80 (LISTEN)\nnginx 1 root 6u IPv6 1 0t0 TCP *:80 (LISTEN)\nsmbd 2 root 6u IPv4 1 0t0 TCP 10.0.0.5:445 (LISTEN)\napp 3 root 6u IPv4 1 0t0 TCP 127.0.0.1:9000 (LISTEN)\napp 3 root 6u IPv6 1 0t0 TCP [::1]:9001 (LISTEN)\nssh 4 root 6u IPv4 1 0t0 TCP 10.0.0.5:22->10.0.0.9:5000 (ESTABLISHED)\nEND\n");
chmod(box("/bin/lsof"),0755);
$path = getenv("PATH");
putenv("PATH=" . box("/bin") . ":$path");
$var = ["BIND_MGT"=>"no"];
$ports = getPortsInUse();
sort($ports);
eq("ports in use: each once, without the ones only this server can reach",["80","445"],$ports);
$var = ["BIND_MGT"=>"yes"];
eq("ports in use: only those on every address when the GUI has its own",["80"],getPortsInUse());
putenv("PATH=$path");

noWarnings("no PHP warnings");
suite_done();
