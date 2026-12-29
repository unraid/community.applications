<?php
/* The Action Centre lists Docker images that no container uses, and can remove them.
   A wrong answer here deletes an image that somebody needs, so this checks what is called
   unused, that nothing is when Docker does not answer properly, and that nothing is forced. */
require_once __DIR__ . "/lib.php";
require_once __DIR__ . "/load_functions.php";

set_error_handler(function ($number, $message, $file, $line) {
	if (error_reporting() & $number) throw new ErrorException($message, 0, $number, $file, $line);
	return true;
});

define("CA_PATHS", ["keptImages" => sys_get_temp_dir() . "/ca-kept-" . getmypid(), "dockerUpdateStatus" => "updates", "extraBlacklist" => "blacklist", "extraDeprecated" => "deprecated",
	"community-templates-displayed" => "displayed", "dockerManTemplates" => sys_get_temp_dir() . "/ca-orphans-" . getmypid()]);
$files = [];
$keep = CA_PATHS['keptImages'];
$dockerRunning = true;
function caIsDockerRunning() { return $GLOBALS['dockerRunning']; }
// The Keep list is a real file, because it is deleted when it is empty.
function readJsonFile($file) { return is_file($file) ? json_decode(file_get_contents($file), true) : ($GLOBALS['files'][$file] ?? []); }
function writeJsonFile($file, $value) {
	if ($file === CA_PATHS['keptImages']) file_put_contents($file, json_encode($value));
	else $GLOBALS['files'][$file] = $value;
}
register_shutdown_function(function () { @unlink(CA_PATHS['keptImages']); });
$infoCalls = 0;
function getAllInfo() { $GLOBALS['infoCalls']++; return [["Name" => "radarr"]]; }
function caIsPublicHttpUrl($url) { return strpos($url, "https://") === 0; }
function readXmlFile($file) { return json_decode(file_get_contents($file), true); }
function getPost($key, $default) { return ["installed" => "action"][$key] ?? $default; }
function changeMax($max) {}
function postReturn($result) { $GLOBALS['reply'] = $result; }
caTestLoadFunctions("include/helpers.php", ["searchArray", "caContainerByName", "mySort"]);
// Not caTestLoadFunctions(): previous_apps() loads its helpers from __DIR__, which would be tests/.
$include = dirname(__DIR__) . "/source/community.applications/usr/local/emhttp/plugins/community.applications/include";
preg_match('/^function previous_apps\(.*?^\}/ms', file_get_contents("$include/exec.php"), $match);
eval(str_replace("__DIR__", var_export($include, true), $match[0]));

class DockerUtil {
	static function parseImageTag($image) {
		if (strpos($image, "sha256:") === 0) return ["strRepo" => substr($image, 7, 12), "strTag" => "latest"];
		if (strpos($image, "/") === false) $image = "library/$image";
		$colon = strpos($image, ":", strrpos($image, "/"));
		return ["strRepo" => $colon ? substr($image, 0, $colon) : $image, "strTag" => $colon ? substr($image, $colon + 1) : "latest"];
	}
	static function ensureImageTag($image) { return implode(":", self::parseImageTag($image)); }
	static function loadJSON($path) { return $GLOBALS['files'][$path] ?? []; }
	static function saveJSON($path, $value) { $GLOBALS['files'][$path] = $value; }
}

/** Stands in for the Docker API. A reply is the line Docker sends, and its status. */
class FakeDocker {
	public $images = [], $containers = [], $deleted = [], $replies = [], $refuse = null, $refuseOnly = null;
	function humanTiming($time) { return "2 days ago"; }
	function getDockerJSON($url, $method = 'GET', &$code = null, $callback = null) {
		if ($method === 'DELETE') {
			$this->deleted[] = $url;
			$refuse = $this->refuse && ($this->refuseOnly === null || $this->refuseOnly === $url);
			$code = $refuse ? "in use" : true;
			return $refuse ? ["message" => $this->refuse] : [];
		}
		$kind = strpos($url, "/images/") === 0 ? "images" : "containers";
		// Like Docker, leave out the stopped containers unless all of them are asked for.
		$data = array_values(array_filter($this->$kind, function ($item) use ($url) {
			return ($item["State"] ?? "running") === "running" || strpos($url, "all=1") !== false;
		}));
		[$code, $line] = $this->replies[$kind] ?? [true, json_encode($data)];
		if ($line !== null) $callback($line);
		$data = json_decode((string)$line, true);
		return is_array($data) ? $data : [];
	}
}

function id(string $digit): string { return "sha256:" . str_repeat($digit, 64); }
function image(string $digit, array $tags, int $size = 5000000, array $digests = []): array {
	return ["Id" => id($digit), "RepoTags" => $tags, "RepoDigests" => $digests, "Size" => $size, "Created" => 1700000000];
}
function listed(): array { return array_keys(OrphanedImages::find()); }

require_once "$include/orphaned_images.php";
$DockerClient = $docker = new FakeDocker();

// What is unused
$docker->images = [image("1", ["me/used:latest"]), image("2", ["me/small:1"], 2000000), image("3", ["me/large:1"], 3000000000), image("4", ["registry:2"])];
$docker->containers = [["ImageID" => id("1"), "Image" => "me/used", "State" => "exited"], ["ImageID" => id("9"), "Image" => "registry:2"]];
eq("only images without a container are listed, the largest first", [id("3"), id("2")], listed());
ok("an image is in use when a container names its tag, even under another ID", !in_array(id("4"), listed(), true));

// Docker does not give a complete answer
$docker->containers = [];
eq("a server without containers has only unused images", 4, count(listed()));
foreach (["an error status" => ["Server error", '{"message":"broken"}'], "no reply" => [null, null], "a reply that is cut off" => [true, '[{"ImageID":']] as $case => $reply) {
	$docker->replies = ["containers" => $reply];
	eq("the container list has $case: no image is called unused", [], listed());
	ok("the container list has $case: nothing can be removed", OrphanedImages::remove(id("2")) !== true && $docker->deleted === []);
}
$docker->replies = [];
$docker->containers = [["Image" => "me/unknown"]];
eq("a container without an image ID: no image is called unused", [], listed());
$docker->containers = [];
$dockerRunning = false;
eq("Docker is not running: the list is empty", [], listed());
$dockerRunning = true;

// Keep
OrphanedImages::keep(id("3"));
[$list, $kept] = OrphanedImages::split();
ok("a kept image is hidden", !isset($list[id("3")]) && isset($kept[id("3")]));
$docker->images[2] = image("5", ["me/large:1"]);
$docker->images[] = image("3", [], 3000000000, ["me/large@sha256:abc"]);
[$list, $kept] = OrphanedImages::split();
ok("a newer image with the kept tag stays hidden", isset($kept[id("5")]));
ok("the old version without a tag is listed", isset($list[id("3")]));
OrphanedImages::keep(id("3"));
ok("an image without a tag is kept by its ID", in_array(id("3"), readJsonFile($keep), true));
OrphanedImages::keep("sha256:nonsense");
eq("an unknown ID is not stored", 2, count(readJsonFile($keep)));
$docker->containers = [["ImageID" => id("5"), "Image" => "me/large:1"]];
OrphanedImages::showKept();
eq("Show again lists the orphans and leaves a kept image that is now in use", ["me/large:1"], readJsonFile($keep));
$result = OrphanedImages::display();
eq("a kept image in use is not counted as hidden, but the settings can clear the list", [0, true], [$result['kept'], $result['hasKeepList']]);
OrphanedImages::clearKept();
ok("clearing the list forgets that one too, and deletes the file", !is_file($keep));
eq("without a list there is nothing to clear", false, OrphanedImages::display()['hasKeepList']);
$docker->containers = [];
foreach (listed() as $id) OrphanedImages::keep($id);
$templates = [];
$caSettings = ["maxPerPage" => 24];
eq("no apps, and every orphan is kept: the Action Centre is hidden", false, previous_apps(true));
previous_apps();
ok("no apps, and every orphan is kept: opening it sends the user home", isset($reply['goHome']));
OrphanedImages::showKept();
ok("showing the last kept image deletes the file", !is_file($keep));
eq("no apps, but an orphan: the Action Centre is shown", true, previous_apps(true));
previous_apps();
ok("no apps, but an orphan: opening it stays there, without counting an update", !isset($reply['goHome']) && $reply['updateCount'] === 0);

// Remove
$docker->images = [image("1", ["me/one:latest"]), image("2", ["me/two:1", "me/two:2"]), image("3", [])];
$files['updates'] = ["me/one:latest" => ["status" => "true"], "me/other:latest" => ["status" => "true"]];
eq("an unused image is removed", true, OrphanedImages::remove(id("1")));
eq("its update status is removed, and no other", ["me/other:latest"], array_keys($files['updates']));
OrphanedImages::remove(id("2"));
OrphanedImages::remove(id("3"));
eq("each request removes the ID, or every tag of an image with several, without force",
	["/images/" . id("1"), "/images/me/two:1", "/images/me/two:2", "/images/" . id("3")], $docker->deleted);
$docker->deleted = [];
$docker->containers = [["ImageID" => id("1"), "Image" => "me/one"]];
ok("an image that a container uses since the list was drawn is not removed", OrphanedImages::remove(id("1")) !== true && $docker->deleted === []);
ok("something that is not an image ID is not sent to Docker", OrphanedImages::remove("../containers/x") !== true && $docker->deleted === []);
$docker->refuse = "image is being used";
eq("the reason from Docker is returned", "image is being used", OrphanedImages::remove(id("3")));

// Docker refuses an ID that more than one repository refers to, also when only digests are left
$docker->containers = $docker->deleted = [];
$docker->refuse = null;
$docker->images = [image("1", [], 5000000, ["me/app@sha256:abc", "mirror.io/me/app@sha256:abc"]), image("2", ["host:5000/app:1"], 5000000, ["host:5000/app@sha256:abc", "me/app@sha256:abc"]), image("3", ["me/one:1"], 5000000, ["me/one@sha256:abc"])];
foreach (["1", "2", "3"] as $digit) OrphanedImages::remove(id($digit));
eq("an image from several repositories is removed by each name, and a digest goes with the tag of its repository",
	["/images/me/app@sha256:abc", "/images/mirror.io/me/app@sha256:abc", "/images/host:5000/app:1", "/images/me/app@sha256:abc", "/images/" . id("3")], $docker->deleted);
$docker->images = [image("1", ["me/a:1", "me/a:2"])];
$docker->refuse = "in use";
$docker->refuseOnly = "/images/me/a:2";
$files['updates'] = ["me/a:1" => [], "me/a:2" => []];
eq("a refusal of the second tag is reported", "in use", OrphanedImages::remove(id("1")));
eq("only the tag that is gone loses its update status", ["me/a:2"], array_keys($files['updates']));

// The list
$docker->containers = [];
$docker->images = [image("1", ["me/radarr:nightly"], 1500000000), image("2", ["me/gone:latest"]), image("3", [], 5000000, ["me/runner@sha256:abc"]), image("4", ["me/<b>'x:1"])];
mkdir(CA_PATHS['dockerManTemplates']);
try {
	file_put_contents(CA_PATHS['dockerManTemplates'] . "/a.xml", json_encode(["Name" => "radarr", "Repository" => "me/radarr", "Icon" => "https://example.com/r.png"]));
	file_put_contents(CA_PATHS['dockerManTemplates'] . "/b.xml", json_encode(["Name" => "Gone", "Repository" => "me/gone", "Icon" => "http://192.168.1.1/x"]));
	$infoCalls = 0;
	$result = OrphanedImages::display();
} finally {
	array_map("unlink", glob(CA_PATHS['dockerManTemplates'] . "/*"));
	rmdir(CA_PATHS['dockerManTemplates']);
}
$html = $result['html'];
eq("the list has every orphan", 4, $result['count']);
eq("the installed containers are read once", 1, $infoCalls);
ok("the header has the number and the size", strpos($html, "4 images, up to 1.5 GB can be freed") !== false, $html);
ok("an image of an installed app says so", strpos($html, "Left over from radarr") !== false);
ok("an image of a removed app says so", strpos($html, "From a previous app: Gone") !== false);
ok("an image without a tag gets the name of its repository and its ID", strpos($html, ">me/runner<") !== false && strpos($html, "image ID 333333333333") !== false);
ok("a public icon is used and a local one is not", strpos($html, "https://example.com/r.png") !== false && strpos($html, "192.168") === false);
ok("the name of an image is escaped", strpos($html, "<b>") === false && strpos($html, "&lt;b&gt;&#039;x") !== false);
$docker->images = [];
eq("without orphans there is no list", "", OrphanedImages::display()['html']);

suite_done();
