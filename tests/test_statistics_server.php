<?php
/* Statistics shows where the feed came from. The normal servers had a warning in front of them,
   because their names have (slim) or (full) at the end. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
$dir = sys_get_temp_dir().'/castats'.bin2hex(random_bytes(4));
mkdir($dir);
register_shutdown_function(function () use ($dir) { @unlink("$dir/server"); rmdir($dir); });
define('CA_PATHS', ['currentServer'=>"$dir/server"] + array_fill_keys(['statistics', 'statisticsURL', 'repositoryList', 'invalidXML_txt', 'fixedTemplates_txt', 'lastUpdated-old'], "$dir/none"));
function download_json($url, $file) { return ['fixedTemplates'=>[]]; }
function readJsonFile($file) { return []; }
function getFullGlobals() {}
function pluginDupe() {}
function caIsAdmin() { return false; }
function postReturn($answer) { $GLOBALS['answer'] = $answer; }
$templates = [];
caTestLoadFunctions('include/exec.php', ['statistics']);
foreach (['Primary Server (slim)', 'Primary Server (full)', 'Cloudflare CDN (slim)', 'Cloudflare CDN (full)'] as $server) {
	file_put_contents("$dir/server", $server);
	statistics();
	eq("$server is shown without a warning", $server, $answer['statistics']['currentServer']);
}
unlink("$dir/server");
statistics();
eq('an unknown server is empty', '', $answer['statistics']['currentServer']);
suite_done();
