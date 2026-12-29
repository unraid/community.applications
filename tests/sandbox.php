<?php
/* Loads the real functions of helpers.php, skin.php and exec.php without an Unraid server.

   Every Unraid path in the source (/boot, /var, /tmp/plugins and so on) is changed to a folder in
   a new temporary directory, so the code reads and writes real files there and nothing else. The
   folder is removed when the test ends. /mnt is left alone: the code takes those paths apart as text
   and only looks at the names of the folders there. Tests that need this file start with:

     require_once __DIR__ . "/sandbox.php";

   Downloads never reach the network. $GLOBALS['downloads'] says what each URL returns, and
   $GLOBALS['downloaded'] lists the URLs that were asked for. $GLOBALS['responses'] holds what
   was passed to postReturn(). $GLOBALS['warnings'] holds the PHP warnings, see noWarnings(). */
if ( ! ini_get("short_open_tag") ) {
	fwrite(STDERR,"Run this test with php -d short_open_tag=1, because the plugin uses <? tags.\n");
	exit(1);
}

require_once __DIR__ . "/lib.php";

const PLUGIN_SOURCE = __DIR__ . "/../source/community.applications/usr/local/emhttp/plugins/community.applications";

function sandboxDelete(string $path): void {
	if ( is_dir($path) && ! is_link($path) ) {
		foreach (array_diff(scandir($path),[".",".."]) as $entry) sandboxDelete("$path/$entry");
		@rmdir($path);
	} else
		@unlink($path);
}

/* The name is short and without symbols, because the code under test looks for text in paths. */
$SANDBOX = realpath(sys_get_temp_dir()) . "/casandbox" . bin2hex(random_bytes(4));
if ( preg_match('/[^\w.\/-]/',$SANDBOX) || ! mkdir($SANDBOX) ) {
	fwrite(STDERR,"Can not make the folder $SANDBOX. Set TMPDIR to a folder without spaces that can be written to.\n");
	exit(1);
}
register_shutdown_function(function() use ($SANDBOX) { sandboxDelete($SANDBOX); });

/** Where a path of the server is in the sandbox. */
function box(string $path): string { return $GLOBALS['SANDBOX'] . $path; }

/** Write a file in the sandbox, with its folders. Returns the real path. */
function boxFile(string $path, string $content = ""): string {
	$file = box($path);
	if ( ! is_dir(dirname($file)) ) mkdir(dirname($file),0777,true);
	file_put_contents($file,$content);
	return $file;
}

/** Write a .plg with these attributes in the sandbox. */
function boxPlugin(string $path, array $attributes): string {
	$xml = new SimpleXMLElement("<PLUGIN/>");
	foreach ($attributes as $name => $value) $xml->addAttribute($name,$value);
	return boxFile($path,$xml->asXML());
}

/** Change every path of the server in this source code to the sandbox. */
function sandboxPaths(string $source): string {
	return preg_replace('~(?<=["\'\s{])/(?=(?:boot|var|etc|proc|sys|usr|tmp)/)~',$GLOBALS['SANDBOX']."/",$source);
}

/** The functions and classes of this source code by name, without the code that is outside of them. */
function sourceDeclarations(string $source): array {
	$tokens = PhpToken::tokenize($source);
	$found = [];
	$depth = 0;
	$name = null;
	$code = "";
	foreach ($tokens as $i => $token) {
		if ( $name === null && $depth === 0 && $token->is([T_FUNCTION,T_CLASS]) ) {
			for ($j = $i + 1; $tokens[$j]->is([T_WHITESPACE]); $j++);
			if ( $tokens[$j]->is([T_STRING]) ) $name = $tokens[$j]->text;
		}
		if ( $name !== null ) $code .= $token->text;
		if ( $token->text === "{" || $token->is([T_CURLY_OPEN,T_DOLLAR_OPEN_CURLY_BRACES]) ) $depth++;
		if ( $token->text === "}" && --$depth === 0 && $name !== null ) {
			$found[$name] = $code;
			$name = null;
			$code = "";
		}
	}
	return $found;
}

/** Define the functions of a plugin file, except the ones that a test has already defined. */
function loadPluginFile(string $file): void {
	$source = file_get_contents(PLUGIN_SOURCE . "/$file");
	foreach (sourceDeclarations(sandboxPaths($source)) as $name => $code) {
		if ( ! function_exists($name) && ! class_exists($name,false) ) eval($code);
	}
}

/* PHP warnings, such as "Undefined array key", are collected for noWarnings(). Deprecations differ
   from one PHP version to the next, and calls that the code silences with @ are fine. */
$GLOBALS['warnings'] = [];
set_error_handler(function($number,$message,$file,$line) {
	if ( (error_reporting() & $number) && ! ($number & (E_DEPRECATED | E_USER_DEPRECATED)) ) $GLOBALS['warnings'][] = $message;
	return true;
});

/** Check that there was no PHP warning since the last time this was called. */
function noWarnings(string $name): void {
	$warnings = $GLOBALS['warnings'];
	$GLOBALS['warnings'] = [];
	eq($name,[],$warnings);
}

/* Unraid's functions, and the functions of CA that would leave the sandbox. */
function parse_plugin_cfg($plugin) { return $GLOBALS['pluginCfg'][$plugin] ?? ["theme"=>"black"]; }
function autov($file) { echo $file; }
/* Like Unraid's own: reads an attribute of a .plg. The methods, such as "changes", are elements. */
function plugin($method,$file = "") {
	$xml = @simplexml_load_file($file);
	if ( ! $xml ) return false;
	if ( $method === "changes" ) return (string)$xml->CHANGES;
	return isset($xml[$method]) ? (string)$xml[$method] : false;
}
if ( ! function_exists("markdown") ) {
	function markdown($text) { return "<p>$text</p>\n"; }
}
function postReturn($response) { $GLOBALS['responses'][] = $response; }
if ( ! defined("REAL_DOWNLOADS") ) {
	function download_url($url,$path = "",$bg = false,$timeout = 45) {
		$GLOBALS['downloaded'][] = $url;
		$content = $GLOBALS['downloads'][$url] ?? false;
		if ( $path && $content !== false ) ca_file_put_contents($path,$content);
		return $content;
	}
}

$GLOBALS['responses'] = $GLOBALS['downloads'] = $GLOBALS['downloaded'] = [];
$_POST = ["action"=>"unit_test"];

/* paths.php, except its first lines, which load Unraid's own files. */
$pathsSource = file_get_contents(PLUGIN_SOURCE . "/include/paths.php");
$docroot = box("/usr/local/emhttp");
eval(sandboxPaths(str_replace("?>","",substr($pathsSource,strpos($pathsSource,'$CA = '))))); // $caPaths, $dockerManPaths
$caPaths['logging'] = ""; // debug() writes nothing without a log file

loadPluginFile("include/helpers.php");
loadPluginFile("skins/Narrow/skin.php");
loadPluginFile("include/exec.php");

$sortOrder = ["sortBy"=>"Name","sortDir"=>"Up"];
$caSettings = [
	"dockerSearch"     => "yes",
	"unRaidVersion"    => "7.0.0",
	"favourite"        => "",
	"dynamixTheme"     => "black",
	"hideIncompatible" => "true",
	"hideDeprecated"   => "true",
	"defaultReinstall" => "false",
	"featuredDisable"  => "no",
	"dockerRunning"    => false,
	"maxPerPage"       => 12,
	"dev"              => "no",
];
foreach ([$caPaths['tempFiles'],$caPaths['flashDrive'],$caPaths['dockerManTemplates'],$caPaths['languageInstalled'],box("/var/log/plugins"),box("/tmp/plugins"),box("/boot/config/plugins")] as $folder) {
	if ( ! is_dir($folder) ) mkdir($folder,0777,true);
}

/** Call a function of exec.php the way the page does, and return what it answered. */
function request(string $function, array $post = []) {
	$_POST = ["action"=>$function] + $post;
	$GLOBALS['responses'] = [];
	$function();
	return $GLOBALS['responses'][0] ?? null;
}

/** An app the way the feed download leaves it in $GLOBALS['templates']. */
function app(array $values): array {
	return addMissingVars($values + [
		"Name"        => "app",
		"SortName"    => $values['Name'] ?? "app",
		"Repository"  => "someone/" . strtolower($values['Name'] ?? "app"),
		"RepoName"    => "Someone's Repository",
		"Author"      => "someone",
		"Category"    => "Tools:",
		"Overview"    => "",
		"Displayable" => true,
		"Compatible"  => true,
		"Blacklist"   => false,
		"Deprecated"  => false,
	]);
}

/** Make these apps the feed, with IDs like the feed download gives them. */
function feed(array ...$apps): void {
	global $caPaths;
	foreach ($apps as $id => &$app) $app['ID'] = $app['ID'] ?? $id;
	unset($app);
	writeJsonFile($caPaths['community-templates-info'],$apps);
	$GLOBALS['templates'] = $apps;
}

/** The names of the apps in one of the saved lists. */
function savedNames(string $list): array {
	return array_column(readJsonFile($GLOBALS['caPaths'][$list])['community'] ?? [],"Name");
}
