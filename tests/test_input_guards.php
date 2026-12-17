<?php
/* Feed, settings, language, and display guards from the codebase challenge. */
require_once __DIR__ . "/lib.php";
require_once __DIR__ . "/load_functions.php";

$nginxIni = tempnam(sys_get_temp_dir(), "ca-nginx-");
$varIni = tempnam(sys_get_temp_dir(), "ca-var-");
register_shutdown_function(static function () use ($nginxIni, $varIni) { unlink($nginxIni); unlink($varIni); });
file_put_contents($nginxIni, "NGINX_LANFQDN=\"nas.example.com\"\nNGINX_LANIP6=\"[2606:4700:0:0::99]\"\nNGINX_WANIP=\"203.0.113.7\"\nNGINX_TAILSCALE1FQDN=\"NAS.example.net\"\nNGINX_DEFAULTURL=\"https://docs.example.org\"\n");
file_put_contents($varIni, "NAME=\"Tower\"\nLOCAL_TLD=\"example.edu\"\n");
$_SERVER["HTTP_HOST"] = "proxy.example.com:8443";

define("CA_PATHS", [
	"nginx_ini" => $nginxIni,
	"unRaidVars" => $varIni,
	"pluginProxy" => "https://ca.unraid.net/dl/",
	"community-templates-info" => "/tmp/ca-input-guards-feed",
]);

function readJsonFile($path, $default = []) {
	return [
		["Name" => "Good", "PluginURL" => "https://example.com/good.plg"],
	];
}

function ca_file_put_contents($path, $contents, $flags = 0) {
	$GLOBALS["iniWritten"] = $contents;
	return strlen($contents);
}

caTestLoadFunctions("include/helpers.php", [
	"searchArray",
	"caContainerByName",
	"caHtml",
	"caJsArg",
	"caShortIp",
	"caServerHostnames",
	"caIsPrivateOrLoopbackHost",
	"caIsPublicHttpUrl",
	"caDownloadLandedOnPublicUrl",
	"caPluginInstallUrlInFeed",
	"caLanguageSelectionAllowed",
	"caSettingsValueIsSingleLine",
	"caIniScalar",
	"write_ini_file",
]);
caTestLoadFunctions("skins/Narrow/skin_helpers.php", ["caBuildApplicationHeader"]);

$containers = [
	["Name" => "plex", "Id" => "aaa", "Running" => true],
	["Name" => "nginx", "Id" => "bbb", "Running" => true],
];
eq("missing container is not the first row", null, caContainerByName($containers, "already-removed"));
eq("named container is found", "nginx", caContainerByName($containers, "nginx")["Name"]);

eq("card name is text", "&lt;img src=x onerror=alert(1)&gt;", caHtml("<img src=x onerror=alert(1)>"));
$jsName = caJsArg("');alert(1);//");
ok("feed name does not end the JS string", strpos($jsName, "'") === false);
eq("JS literal keeps the name", "');alert(1);//", json_decode($jsName));
$header = caBuildApplicationHeader([], "<img src=x onerror=alert(1)>", "<b>Author</b>", "Other:");
ok("header keeps the image out of HTML", strpos($header, "<img") === false && strpos($header, "&lt;img") !== false);
ok("header keeps the author out of HTML", strpos($header, "<b>") === false && strpos($header, "&lt;b&gt;") !== false);

ok("feed URL may be installed", caPluginInstallUrlInFeed("https://example.com/good.plg"));
ok("proxied feed URL may be installed", caPluginInstallUrlInFeed("https://ca.unraid.net/dl/https://example.com/good.plg"));
ok("other URL is refused", !caPluginInstallUrlInFeed("https://example.com/evil.plg"));
ok("file URL is refused", !caPluginInstallUrlInFeed("file:///etc/passwd"));

ok("public host is allowed", caIsPublicHttpUrl("https://example.com/plugin.plg"));
ok("loopback host is refused", !caIsPublicHttpUrl("http://127.0.0.1/x.plg"));
eq("server names come from nginx.ini, var.ini and the request",
	["nas.example.com", "2606:4700::99", "203.0.113.7", "nas.example.net", "tower", "tower.example.edu", "proxy.example.com"], caServerHostnames());
$hash = str_repeat("a1", 20);
foreach (["nas.example.com", "NAS.example.com.", "[2606:4700::99]", "[2606:4700:0:0:0:0:0:99]", "[::ffff:203.0.113.7]",
	"203.0.113.7", "3405803783", "0xcb007107", "0313.0.0161.7", "203.0.28935", "0xc0.0xa8.1.1", "100.100.1.1", "nas.example.net", "tower.example.edu", "proxy.example.com:8443",
	"tower", "otherbox", "tower.local.", "192-168-1-5.$hash.myunraid.net", "$hash.unraid.net", "nas.tail1234.ts.net"] as $host) {
	ok("server address $host is refused", !caIsPublicHttpUrl("https://$host/x"));
}
foreach (["connect.myunraid.net", "203.0.113.8", "[2606:4700::98]", "100.128.1.1", "docs.unraid.net", "docs.example.org", "notnas.example.com"] as $host) {
	ok("public site $host is allowed", caIsPublicHttpUrl("https://$host/x"));
}
$curl = curl_init("http://127.0.0.1:1/");
curl_setopt_array($curl, [
	CURLOPT_RETURNTRANSFER => true,
	CURLOPT_CONNECTTIMEOUT_MS => 200,
	CURLOPT_TIMEOUT_MS => 200,
	CURLOPT_FOLLOWLOCATION => true,
]);
curl_exec($curl);
ok("download that lands on loopback is refused", caDownloadLandedOnPublicUrl($curl) === false);

$root = sys_get_temp_dir() . "/ca-lang-" . getmypid();
mkdir($root);
mkdir($root . "/en_US");
try {
	ok("default locale uses the languages directory", caLanguageSelectionAllowed("", $root));
	ok("one language directory is allowed", caLanguageSelectionAllowed("en_US", $root));
	ok("parent traversal is refused", !caLanguageSelectionAllowed("..", $root));
	ok("nested language path is refused", !caLanguageSelectionAllowed("../../../../tmp", $root));
} finally {
	rmdir($root . "/en_US");
	rmdir($root);
}

ok("repository name is one line", caSettingsValueIsSingleLine("bob/repo"));
ok("repository newline is refused", !caSettingsValueIsSingleLine("Bob\"\r\ndev=\"yes"));
write_ini_file("/tmp/ca-input-guards.ini", [
	"dev" => "no",
	"favourite" => "Bob\"\r\ndev=\"yes",
]);
$parsed = parse_ini_string(str_replace("\r\n", "\n", $GLOBALS["iniWritten"]));
eq("favourite cannot create a dev setting", "no", $parsed["dev"]);
ok("injected favourite stays one value", strpos($parsed["favourite"], "\n") === false && strpos($parsed["favourite"], "\"") === false);

suite_done();
