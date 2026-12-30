<?php
/* Cancel in the window of a waiting task. It must never touch a task that has started. */
require_once __DIR__ . "/lib.php";

$script = dirname(__DIR__) . "/source/community.applications/usr/local/emhttp/plugins/community.applications/include/cancel_task.php";
$root = sys_get_temp_dir() . "/ca-cancel-" . getmypid();
$include = "$root/plugins/dynamix/include";
mkdir($include, 0777, true);

/* The task has one status before the lock is taken and another one after it. */
function cancel(array $statuses, string $id = "a1", string $lock = "true"): array {
	global $script, $root, $include;
	file_put_contents("$include/TaskQueue.php", '<?php
$GLOBALS["statuses"] = ' . var_export($statuses, true) . ';
$GLOBALS["calls"] = [];
function called($name) { $GLOBALS["calls"][] = $name; }
function task_read($id) { called("read"); $status = array_shift($GLOBALS["statuses"]); return $id === "a1" && $status ? ["id" => $id, "type" => "docker", "status" => $status] : null; }
function task_type_lock($type) { called("lock $type"); return ' . $lock . '; }
function task_type_unlock($lock) { called("unlock"); }
function task_delete($id) { called("delete $id"); }
function task_publish() { called("publish"); }
register_shutdown_function(function() { echo "\n", json_encode($GLOBALS["calls"]); });
');
	$code = '$docroot = ' . var_export($root, true) . '; $_POST = ["id" => ' . var_export($id, true) . ']; require ' . var_export($script, true) . ';';
	return array_map(fn($line) => json_decode($line, true), explode("\n", (string)shell_exec(escapeshellarg(PHP_BINARY) . " -r " . escapeshellarg($code))));
}

eq("a waiting task is canceled while its queue is locked", [["canceled" => true], ["read", "lock docker", "read", "delete a1", "unlock", "publish"]], cancel(["queued", "queued"]));
eq("a task that started just before the lock is left alone", [["canceled" => false], ["read", "lock docker", "read", "unlock"]], cancel(["queued", "running"]));
eq("a task that is over is left alone", [["canceled" => false], ["read", "lock docker", "read", "unlock"]], cancel(["done", "done"]));
eq("a task that is gone needs no lock", [["canceled" => false], ["read"]], cancel(["queued"], "b2"));
eq("nothing happens without the lock", [["canceled" => false], ["read", "lock docker"]], cancel(["queued", "queued"], "a1", "false"));
unlink("$include/TaskQueue.php");
eq("before Unraid 7.4 there is nothing to cancel", '{"canceled":false}', shell_exec(escapeshellarg(PHP_BINARY) . " -r " . escapeshellarg('$docroot = ' . var_export($root, true) . '; require ' . var_export($script, true) . ';')));

foreach (["", "/plugins", "/plugins/dynamix", "/plugins/dynamix/include"] as $folder) $folders[] = $root . $folder;
array_map("rmdir", array_reverse($folders));
suite_done();
