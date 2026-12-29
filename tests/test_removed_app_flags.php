<?php
/* The feed can list an image as deprecated or blacklisted, with a comment from the moderator.
   That list is for apps that are no longer in the feed: Installed Apps, Previously Installed and
   the action centre all have to use it for them. An app in the feed has flags of its own. It can
   share its image with a deprecated app and must not be shown as deprecated because of that.
   An app is in the feed when its template URL or its exact image, with the tag, is. */
require_once __DIR__ . "/lib.php";
require_once __DIR__ . "/load_functions.php";

// Any PHP warning, such as "Undefined array key", stops the test. Calls silenced with @ are ignored.
set_error_handler(function ($number, $message, $file, $line) {
	if (error_reporting() & $number) throw new ErrorException($message, 0, $number, $file, $line);
	return true;
});

$dir = sys_get_temp_dir() . "/ca-removed-app-" . getmypid();
define("CA_PATHS", ["dockerManTemplates" => $dir, "extraBlacklist" => "blacklist", "extraDeprecated" => "deprecated",
	"dockerUpdateStatus" => "updates", "community-templates-displayed" => "displayed"]);
$files = []; // The JSON files, by the names above.
function readJsonFile($file) { return $GLOBALS['files'][$file] ?? []; }
function writeJsonFile($file, $value) { $GLOBALS['files'][$file] = $value; }
function getPost($key, $default) { return ["installed" => $GLOBALS['view'], "filter" => "docker"][$key] ?? $default; }
function getAllInfo() { return $GLOBALS['containers']; }
function readXmlFile($file) { return $GLOBALS['userTemplate']; }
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

const COMMENT = "Use the new app instead.";
const VIEWS = ["Installed Apps" => "true", "Previously Installed" => "", "the action centre" => "action"];

function app(string $repository, array $values = []): array {
	return $values + ["Name" => "app", "Repository" => $repository, "Overview" => "An app", "Blacklist" => false, "Deprecated" => false];
}

/** Set up the server with one app. It has a container, except in Previously Installed. */
function setUp(string $view, array $userTemplate, array $feed, array $blacklist, array $deprecated): void {
	$GLOBALS['view'] = $view;
	$image = $userTemplate['Repository'];
	$GLOBALS['containers'] = $view === "" ? [] : [["Name" => "app", "Image" => strpos($image, ":") ? $image : "$image:latest"]];
	$GLOBALS['userTemplate'] = $userTemplate;
	$GLOBALS['templates'] = $feed;
	$GLOBALS['files'] = ["blacklist" => $blacklist, "deprecated" => $deprecated];
}

/** What a view lists: [blacklisted, deprecated, comment] for each app. */
function listed(string $view, array $userTemplate, array $feed, array $blacklist, array $deprecated): array {
	setUp($view, $userTemplate, $feed, $blacklist, $deprecated);
	previous_apps();
	return array_map(fn($app) => [$app['Blacklist'], $app['Deprecated'], $app['ModeratorComment'] ?? null],
		$GLOBALS['files']['displayed']['community']);
}

// The Action Centre also asks Docker for orphaned images. Here Docker has none.
$DockerClient = new class { function getDockerJSON() { return []; } };
$GLOBALS['caSettings'] = ["maxPerPage" => 24, "hideIncompatible" => "true"];
$GLOBALS['sortOrder'] = ["sortBy" => "Name", "sortDir" => "Up"];
$url = "https://example.invalid/app.xml";
$otherUrl = "https://example.invalid/other.xml";
$flagged = ["ID" => 2, "TemplateURL" => $otherUrl, "Deprecated" => true, "ModeratorComment" => "Its own comment."];

mkdir($dir);
touch("$dir/my-app.xml");
try {
	echo "Results are [blacklisted, deprecated, comment] for each app a view lists\n";
	foreach (VIEWS as $name => $view) {
		foreach (["someone/app", "someone/app:2"] as $image) {
			$onList = [$image => COMMENT];
			// The same image with another tag is another app. Its flags are not for this one.
			$other = $image === "someone/app" ? "someone/app:other" : "someone/app";
			$feeds = [
				"" => [],
				", with $other in the feed" => [app($other, ["ID" => 3])],
				", with $other deprecated in the feed" => [app($other, $flagged)],
				", with $other blacklisted in the feed" => [app($other, ["ID" => 3, "Blacklist" => true])],
			];
			foreach ($feeds as $also => $feed) {
				$removed = app($image, ["TemplateURL" => $url]);
				eq("$name: a removed app with the deprecated image $image is deprecated and has the comment$also",
					[[false, true, COMMENT]], listed($view, $removed, $feed, [], $onList));
				// Previously Installed leaves blacklisted apps out, whether they are in the feed or not.
				eq("$name: a removed app with the blacklisted image $image " . ($view === "" ? "is left out" : "is blacklisted and has the comment") . $also,
					$view === "" ? [] : [[true, false, COMMENT]], listed($view, $removed, $feed, $onList, []));
			}
		}

		$onList = ["someone/app" => COMMENT];
		// The action centre lists only apps that need attention.
		$unflagged = $view === "action" ? [] : [[false, false, null]];
		eq("$name: a removed app is not flagged for another image", $unflagged,
			listed($view, app("someone/app"), [], ["someone/app:2" => COMMENT], ["someone/other" => COMMENT]));

		$healthy = app("someone/app", ["ID" => 1, "TemplateURL" => $url]);
		$cases = [
			"found by its template URL" => [app("someone/app", ["TemplateURL" => $url]), [app("someone/app", $flagged), $healthy]],
			"found by its image" => [app("someone/app"), [$healthy, app("someone/app", $flagged)]],
			"found by its image when a deprecated app has another tag" => [app("someone/app"), [app("someone/app:2", $flagged), $healthy]],
			"that has moved to another image" => [app("someone/app", ["TemplateURL" => $url]), [app("someone/moved", ["ID" => 1, "TemplateURL" => $url])]],
		];
		foreach ($cases as $case => [$userTemplate, $feed]) {
			eq("$name: a healthy app in the feed, $case, is not flagged by the lists", $unflagged,
				listed($view, $userTemplate, $feed, $onList, $onList));
		}
		eq("$name: a deprecated app in the feed keeps its own flag and comment", [[false, true, "Its own comment."]],
			listed($view, app("someone/app", ["TemplateURL" => $otherUrl]), [$healthy, app("someone/app", $flagged)], $onList, $onList));
		foreach (["on the lists" => $onList, "not on the lists" => []] as $which => $list) {
			eq("$name: a deprecated app that has moved from an image $which has its own flag and comment", [[false, true, "Its own comment."]],
				listed($view, app("someone/app", ["TemplateURL" => $otherUrl]), [app("someone/moved", $flagged)], $list, $list));
		}
		eq("$name: a blacklisted app that has moved to another image " . ($view === "" ? "is left out" : "is blacklisted and has its own comment"),
			$view === "" ? [] : [[true, false, "Its own comment."]],
			listed($view, app("someone/app", ["TemplateURL" => $otherUrl]), [app("someone/moved", ["Blacklist" => true, "Deprecated" => false] + $flagged)], [], []));
	}

	// The menu hides Previously Installed when this count is 0, so it has to match the list.
	foreach (["deprecated" => [[], $onList, 1], "blacklisted" => [$onList, [], 0]] as $kind => [$blacklist, $deprecated, $count]) {
		setUp("", app("someone/app"), [], $blacklist, $deprecated);
		eq("the menu counts the removed apps with a $kind image in Previously Installed", $count, PreviousAppsHelpers::installedAndPreviousCounts()['prevDocker']);
	}
} finally {
	unlink("$dir/my-app.xml");
	rmdir($dir);
}

suite_done();
