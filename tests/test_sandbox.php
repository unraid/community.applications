<?php
/* The other tests rely on sandbox.php to keep the plugin's code away from the real system. This
   checks that, and that it still finds the functions. */
require_once __DIR__ . "/sandbox.php";

$outside = array_filter($caPaths,fn($path) => is_string($path) && str_starts_with($path,"/") && ! str_starts_with($path,$SANDBOX));
eq("every local path of paths.php is in the sandbox, except the appdata share",["defaultAppdataPath"=>"/mnt/user/appdata/"],$outside);
$outside = array_filter($dockerManPaths,fn($path) => ! str_starts_with($path,$SANDBOX));
eq("every path of dockerMan is in the sandbox",[],$outside);

foreach (["include/helpers.php","include/exec.php","skins/Narrow/skin.php"] as $file) {
	$source = file_get_contents(PLUGIN_SOURCE . "/$file");
	preg_match_all('~["\'\s{]/(?:boot|var|etc|proc|sys|usr|tmp)/[^"\'\s]*~',sandboxPaths($source),$left);
	eq("$file has no path of the server left",[],array_values(array_filter($left[0],fn($path) => ! str_starts_with(ltrim($path," \t\n\"'{"),$SANDBOX))));

	preg_match_all('/^function\s+(\w+)/m',$source,$functions);
	$missing = array_values(array_filter($functions[1],fn($name) => ! function_exists($name)));
	eq("all " . count($functions[1]) . " functions of $file are loaded",[],$missing);
}
noWarnings("loading the plugin gives no PHP warnings");

suite_done();
