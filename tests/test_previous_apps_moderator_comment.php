<?php
/* The feed can list an image as deprecated or blacklisted, with a comment from the moderator.
   When an installed app that is no longer in the feed uses the image, the action centre has to
   list the app, flagged and with that comment. Beta once looked the deprecated comment up by the
   wrong key, so it was always blank (#330).

   Beta has a file with this name. It loads code that is not in next, so it cannot run there. */
require_once __DIR__ . "/lib.php";
require_once __DIR__ . "/load_functions.php";

// Any PHP warning, such as "Undefined array key", stops the test. Calls silenced with @ are ignored.
set_error_handler(function ($number, $message, $file, $line) {
	if (error_reporting() & $number) throw new ErrorException($message, 0, $number, $file, $line);
	return true;
});

$dir = sys_get_temp_dir() . "/ca-moderator-comment-" . getmypid();
define("CA_PATHS", ["dockerManTemplates" => $dir, "extraBlacklist" => "blacklist", "extraDeprecated" => "deprecated",
	"dockerUpdateStatus" => "updates", "community-templates-displayed" => "displayed"]);
$files = []; // The JSON files, by the names above.
function readJsonFile($file) { return $GLOBALS['files'][$file] ?? []; }
function writeJsonFile($file, $value) { $GLOBALS['files'][$file] = $value; }
function getPost($key, $default) { return ["installed" => "action", "filter" => "docker"][$key] ?? $default; }
function getAllInfo() { return [["Name" => "old-app", "Image" => "someone/old-app:latest"]]; }
function readXmlFile($file) {
	return ["Name" => "old-app", "Repository" => "someone/old-app", "Overview" => "Old app", "Blacklist" => false, "Deprecated" => false];
}
function caIsDockerRunning() { return true; }
function fixDescription($text) { return $text; }
function changeMax($max) {}
function postReturn($result) {}
caTestLoadFunctions("include/helpers.php", ["startsWith", "searchArray", "mySort"]);

// Not caTestLoadFunctions(): previous_apps() loads its helpers from __DIR__, which would be tests/.
$include = dirname(__DIR__) . "/source/community.applications/usr/local/emhttp/plugins/community.applications/include";
if (!preg_match('/^function previous_apps\(.*?^\}/ms', file_get_contents("$include/exec.php"), $match)) {
	throw new RuntimeException("Missing production function: previous_apps");
}
eval(str_replace("__DIR__", var_export($include, true), $match[0]));

/** What the action centre lists for the installed app. */
function actionCentre(array $blacklist, array $deprecated, array $updates = []): array {
	$GLOBALS['files'] = ["blacklist" => $blacklist, "deprecated" => $deprecated, "updates" => $updates];
	previous_apps();
	return $GLOBALS['files']['displayed']['community'];
}

// The Action Centre also asks Docker for orphaned images. Here Docker has none.
$DockerClient = new class { function getDockerJSON() { return []; } };
$GLOBALS['templates'] = []; // The app is not in the feed.
$GLOBALS['caSettings'] = ["maxPerPage" => 24];
$GLOBALS['sortOrder'] = ["sortBy" => "Name", "sortDir" => "Up"];
$comment = "Use the new app instead.";
$listed = ["someone/old-app" => $comment];
$update = ["someone/old-app:latest" => ["status" => "false"]];

mkdir($dir);
touch("$dir/my-old-app.xml");
try {
	foreach (["without an update" => [], "with an update" => $update] as $case => $updates) {
		$apps = actionCentre([], $listed, $updates);
		eq("deprecated image, app $case: the action centre lists the app", 1, count($apps));
		eq("deprecated image, app $case: the update is recognised only if there is one", $updates !== [], $apps[0]['UpdateAvailable'] ?? false);
		eq("deprecated image, app $case: it is flagged as deprecated", true, $apps[0]['Deprecated'] ?? null);
		eq("deprecated image, app $case: it is not flagged as blacklisted", false, $apps[0]['Blacklist'] ?? null);
		eq("deprecated image, app $case: it carries the moderator's comment", $comment, $apps[0]['ModeratorComment'] ?? null);

		$apps = actionCentre($listed, [], $updates);
		eq("blacklisted image, app $case: the action centre lists the app", 1, count($apps));
		eq("blacklisted image, app $case: the update is recognised only if there is one", $updates !== [], $apps[0]['UpdateAvailable'] ?? false);
		eq("blacklisted image, app $case: it is flagged as blacklisted", true, $apps[0]['Blacklist'] ?? null);
		eq("blacklisted image, app $case: it is not flagged as deprecated", false, $apps[0]['Deprecated'] ?? null);
		eq("blacklisted image, app $case: it carries the moderator's comment", $comment, $apps[0]['ModeratorComment'] ?? null);
	}
	eq("another image is listed: the action centre leaves the app out", [], actionCentre([], ["someone/other-app" => $comment]));
} finally {
	unlink("$dir/my-old-app.xml");
	rmdir($dir);
}

suite_done();
