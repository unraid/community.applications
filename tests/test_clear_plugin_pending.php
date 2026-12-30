<?php
/* A canceled bulk install must not leave its plugins marked as in progress. */
require_once __DIR__ . "/lib.php";
require_once __DIR__ . "/load_functions.php";

$dir = sys_get_temp_dir() . "/ca-pending-" . getmypid() . "/";
mkdir($dir . "sub", 0777, true);
define("CA_PATHS", ["pluginPending" => $dir]);
function getPost($name, $default) { return $GLOBALS["posted"] ?? $default; }
function postReturn($value) { $GLOBALS["returned"] = $value; }
caTestLoadFunctions("include/exec.php", ["saveMultiPluginPending", "clearMultiPluginPending"]);

$posted = "https://example.com/one.plg*https://example.com/two.plg*";
saveMultiPluginPending();
ok("both plugins of the bulk install are marked as pending", is_file($dir."one.plg") && is_file($dir."two.plg"));
touch($dir . "other.plg");
clearMultiPluginPending();
ok("the canceled plugins are no longer pending", !is_file($dir."one.plg") && !is_file($dir."two.plg"));
ok("a plugin of another install stays pending", is_file($dir."other.plg"));
eq("the request is answered", ["status" => "ok"], $returned);

touch(dirname($dir) . "/ca-pending-outside.plg");
$posted = "../ca-pending-outside.plg*..*sub*missing.plg";
clearMultiPluginPending();
ok("nothing outside the folder is removed", is_file(dirname($dir) . "/ca-pending-outside.plg"));
ok("a folder is left alone", is_dir($dir . "sub"));

unlink(dirname($dir) . "/ca-pending-outside.plg");
unlink($dir . "other.plg");
rmdir($dir . "sub");
rmdir($dir);

// Another tab can have updated the feed, and most requests of this tab are refused then. This one does not use the feed.
preg_match('/^if \( ! empty\(\$_POST\[.caFeedCheck.\]\).*?^}/ms', file_get_contents(dirname(__DIR__) . "/source/community.applications/usr/local/emhttp/plugins/community.applications/include/exec.php"), $guard);
$paths = str_replace("CA_PATHS['registeredTabs']", "'/nowhere'", $guard[0]);
foreach (["clearMultiPluginPending" => null, "verifyMultiInstall" => null, "saveMultiPluginPending" => ["feedUpdated" => true]] as $action => $expected) {
	$_POST = ["action" => $action, "caFeedCheck" => "true", "tabId" => "gone"];
	$returned = null;
	(function() use ($paths) { eval($paths); })();
	eq("$action after another tab updated the feed", $expected, $returned);
}
suite_done();
