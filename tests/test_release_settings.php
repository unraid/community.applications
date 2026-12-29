<?php
/* Settings for debugging that must never be in a release, and files that must be valid. */
require_once __DIR__ . "/lib.php";
$root = __DIR__ . "/../source/community.applications/usr/local/emhttp/plugins/community.applications";

$paths = file_get_contents("$root/include/paths.php");
foreach (["localONLY","humanReadable"] as $name) ok("paths.php: $name is false",preg_match('/^\$caPaths\[\'' . $name . '\'\]\s*=\s*false;/m',$paths) === 1);
ok("notices.php: \$local is false",preg_match('/^\$local\s*=\s*false;/m',file_get_contents("$root/scripts/notices.php")) === 1);

$defaults = parse_ini_file("$root/default.cfg");
ok("default.cfg can be read",is_array($defaults));
eq("default.cfg: incompatible and deprecated apps are hidden",["true","true"],[$defaults['hideIncompatible'] ?? null,$defaults['hideDeprecated'] ?? null]);
eq("default.cfg: debugging and developer mode are off",["no","no"],[$defaults['debugging'] ?? null,$defaults['dev'] ?? null]);
ok("default.cfg: the page size is one that the menu has",in_array($defaults['maxPerPage'] ?? null,["12","24","48","96"],true));

$files = new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)),'/\.php$/');
foreach ($files as $file) {
	$output = [];
	exec(escapeshellarg(PHP_BINARY) . " -d short_open_tag=1 -d display_errors=1 -d error_reporting=" . (E_ALL & ~E_DEPRECATED) . " -l " . escapeshellarg($file) . " 2>&1",$output,$status);
	ok("valid PHP: " . substr($file,strlen($root) + 1),$status === 0,implode(" ",$output));
}

suite_done();
