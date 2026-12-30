<?php
/* Clearing every task and pending plugin, and asking whether a task failed. Both run as their own request. */
require_once __DIR__ . "/lib.php";

$source = dirname(__DIR__) . "/source/community.applications/usr/local/emhttp/plugins/community.applications/include";
$root = sys_get_temp_dir() . "/ca-requests-" . getmypid();
$ca = "$root/plugins/community.applications/include";
$dynamix = "$root/plugins/dynamix/include";
foreach ([$ca, $dynamix, "$root/tasks", "$root/pending/folder", "$root/logs"] as $folder) mkdir($folder, 0777, true);
symlink("$source/install_log_helpers.php", "$ca/install_log_helpers.php");
file_put_contents("$ca/paths.php", '<?php const CA_PATHS = ' . var_export(["tasks" => "$root/tasks", "installLogs" => "$root/logs", "pluginPending" => "$root/pending/"], true) . '; function parse_plugin_cfg() { return ["display" => ["locale" => "de_DE"]]; }');
file_put_contents("$ca/helpers.php", '<?php function tr($text) { return $text === "The command failed" && $GLOBALS["login_locale"] === "de_DE" ? "Der Befehl schlug fehl" : $text; }');
file_put_contents("$dynamix/Translations.php", '<?php');

function request(string $script, array $post, string $method = "POST"): array {
	global $source, $root;
	$code = '$docroot = ' . var_export($root, true) . '; $_SERVER["REQUEST_METHOD"] = ' . var_export($method, true) . '; $_POST = ' . var_export($post, true) . '; require ' . var_export("$source/$script", true) . ';';
	return array_map(fn($line) => json_decode($line, true), explode("\n", (string)shell_exec(escapeshellarg(PHP_BINARY) . " -r " . escapeshellarg($code))));
}
function task(string $id, array $task, string $log = "") {
	global $root;
	file_put_contents("$root/tasks/$id.json", json_encode($task + ["id" => $id, "type" => "plugins", "cmd" => "plugin update $id.plg", "title" => $id, "status" => "done", "finished" => time()]));
	file_put_contents("$root/tasks/$id.log", $log);
}
$names = fn($folder) => array_map("basename", glob("$root/$folder"));

// Whether a task failed.
task("a1", ["type" => "docker", "cmd" => "update_container plex*sonarr"], "addLog\0Der Befehl schlug fehl\x1e_DONE_\x1e");
task("a2", ["type" => "docker", "cmd" => "update_container plex"], "addLog\0ok\x1e_DONE_\x1e");
eq("a failure that is only in the translated log is found", [["saved" => ["a1", "a2"], "pending" => [], "failed" => ["a1"]]], request("save_install_logs.php", ["tasks" => ["a1", "a2"], "result" => 1]));
eq("other pages do not ask for it", [["saved" => ["a1"], "pending" => []]], request("save_install_logs.php", ["tasks" => ["a1"]]));
array_map("unlink", array_merge(glob("$root/tasks/*"), glob("$root/logs/*")));

// A task queue in which "b3" needs a kill and "b4" survives even that.
$queue = '<?php
const TASK_TYPES = ["plugins", "docker", "vmaction"];
$GLOBALS["calls"] = [];
$GLOBALS["alive"] = ["b2" => "TERM", "b3" => "KILL", "b4" => "never"];
function task_dir() { return CA_PATHS["tasks"]; }
/* Whether another request could start a task of this type now. */
function free($type) { $lock = fopen(task_dir() . "/.$type.lock", "c"); $free = flock($lock, LOCK_EX | LOCK_NB); fclose($lock); return $free; }
function called($name) { $GLOBALS["calls"][] = implode("", array_map(fn($type) => free($type) ? "$type IS FREE, " : "", TASK_TYPES)) . $name; }
function task_type_unlock($lock) { $GLOBALS["pending"] = count(glob(CA_PATHS["pluginPending"] . "*.plg")); fclose($lock); }
function task_list() { return array_map(fn($file) => json_decode(file_get_contents($file), true), glob(CA_PATHS["tasks"] . "/*.json")); }
function task_write($task) { return file_put_contents(CA_PATHS["tasks"] . "/$task[id].json", json_encode($task)); }
function task_process_group_alive($task) { return isset($GLOBALS["alive"][$task["id"]]); }
function task_signal_group($task, $signal) { called("$signal $task[id]"); if ($GLOBALS["alive"][$task["id"]] === $signal) unset($GLOBALS["alive"][$task["id"]]); }
function task_wait_group_exit($task) { return !task_process_group_alive($task); }
function task_delete($id) { called("delete $id"); unlink(CA_PATHS["tasks"] . "/$id.json"); unlink(CA_PATHS["tasks"] . "/$id.log"); }
function task_publish() { $GLOBALS["calls"][] = "publish, " . $GLOBALS["pending"] . " pending, " . (free("plugins") ? "unlocked" : "LOCKED") . (ignore_user_abort() ? "" : ", CAN BE CUT OFF"); }
register_shutdown_function(function() { echo "\n", json_encode($GLOBALS["calls"]); });
';
file_put_contents("$dynamix/TaskQueue.php", $queue);
function tasks() {
	task("b1", [], "finished");
	task("b2", ["status" => "running", "finished" => 0], "stopped");
	task("b3", ["status" => "aborting", "finished" => 0, "type" => "docker"], "killed");
	task("b5", ["status" => "running", "finished" => 0], "no process");
	task("b6", ["status" => "queued", "finished" => 0]);
	task("b7", ["type" => "vmaction"], "vm");
	touch($GLOBALS["root"] . "/pending/one.plg");
	touch($GLOBALS["root"] . "/pending/lang-de_DE.xml");
}
tasks();
eq("a request that is not a POST clears nothing", [["left" => 0]], request("clear_tasks.php", [], "GET"));
eq("and leaves the tasks and pending plugins", [6, 3], [count($names("tasks/*.json")), count($names("pending/*"))]);
eq("every task is stopped if needed and removed, and no other task can start before the pending plugins are gone too", [["left" => 0],
	["delete b1", "TERM b2", "delete b2", "delete b5", "delete b6", "TERM b3", "KILL b3", "delete b3", "delete b7", "publish, 0 pending, unlocked"]], request("clear_tasks.php", []));
eq("no task is left", [], $names("tasks/*"));
eq("no plugin is pending, and a folder is left alone", ["folder"], $names("pending/*"));
eq("the logs of the tasks that ran are kept", ["b1.json", "b2.json", "b3.json", "b5.json", "b7.json"], $names("logs/*.json"));
eq("with their output", "stopped", file_get_contents("$root/logs/b2.log"));
$saved = json_decode(file_get_contents("$root/logs/b2.json"), true);
ok("and as stopped", $saved["status"] === "error" && $saved["abort_requested"] > 0);

task("b4", ["status" => "running", "finished" => 0]);
eq("a task that cannot be stopped is reported", ["left" => 1], request("clear_tasks.php", [])[0]);
eq("and stays in the list", ["b4.json"], $names("tasks/*.json"));

task("b8", ["type" => "docker"]);
touch("$root/pending/one.plg");
$stuck = fopen("$root/tasks/.docker.lock", "c");
flock($stuck, LOCK_EX);
eq("something stuck that keeps the docker lock does not hang the button", ["left" => 2], request("clear_tasks.php", [])[0]);
eq("its tasks stay, and the pending plugins are cleared", [["b4.json", "b8.json"], ["folder"]], [$names("tasks/*.json"), $names("pending/*")]);
fclose($stuck);
unlink("$root/tasks/b8.json");

unlink("$dynamix/TaskQueue.php");
touch("$root/pending/one.plg");
eq("before Unraid 7.4 only the pending plugins are cleared", [["left" => 0]], request("clear_tasks.php", []));
eq("which works", [["folder"], ["b4.json"]], [$names("pending/*"), $names("tasks/*.json")]);

exec("rm -rf " . escapeshellarg($root));
suite_done();
