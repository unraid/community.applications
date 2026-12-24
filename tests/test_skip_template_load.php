<?php
/* exec.php does not load the templates for the actions listed in caLoadGlobals().
   A listed action that reads them would get an empty list and no error, so this test
   follows the code of every listed action and fails if the first use is a read. */
require_once __DIR__ . "/lib.php";
require_once __DIR__ . "/load_functions.php";

/**
 * Finds reads of $GLOBALS['templates'] that can happen before the code sets it.
 *
 * Limits: it does not follow function names built at run time, and it counts a load
 * after && or || as one that always happens.
 */
class TemplateUse {
	private const LOADERS = ["getglobals", "getfullglobals"];
	/** @var array<string,array> lowercase function or method name => bodies */
	private array $functions = [];
	private array $active = [];
	/** @var string[] */
	public array $reads = [];
	/** @var array<string,true> functions that were followed */
	public array $followed = [];

	/** Tokens without whitespace and comments. */
	public static function tokens(string $source): array {
		$skip = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML];
		$tokens = array_filter(token_get_all($source), fn($t) => !is_array($t) || !in_array($t[0], $skip, true));
		return array_map(fn($t) => is_array($t) ? $t : [0, $t, 0], array_values($tokens));
	}

	/** Index after the bracket that closes the one at $start. */
	private static function after(array $tokens, int $start): int {
		for ($i = $start, $depth = 0; $i < count($tokens); $i++) {
			if (in_array($tokens[$i][1], ["{", "\${", "(", "["], true)) $depth++;
			if (in_array($tokens[$i][1], ["}", ")", "]"], true) && --$depth === 0) return $i + 1;
		}
		throw new RuntimeException("Unbalanced brackets");
	}

	/** Remember every named function in the source. Returns the tokens outside them. */
	public function add(string $source): array {
		$tokens = self::tokens($source);
		$outside = [];
		for ($i = 0; $i < count($tokens); $i++) {
			$name = $i + 1 < count($tokens) && $tokens[$i + 1][1] === "&" ? $i + 2 : $i + 1;
			if ($tokens[$i][0] !== T_FUNCTION || ($tokens[$name][0] ?? 0) !== T_STRING) {
				$outside[] = $tokens[$i];
				continue;
			}
			for ($open = $name; !in_array($tokens[$open][1], ["{", ";"], true); $open++);
			if ($tokens[$open][1] === ";") { $i = $open; continue; }
			$end = self::after($tokens, $open);
			$this->functions[strtolower($tokens[$name][1])][] = array_slice($tokens, $open + 1, $end - $open - 2);
			$i = $end - 1;
		}
		return $outside;
	}

	/**
	 * Follow the code in source order, into the functions it calls.
	 *
	 * @param  bool $loaded Whether the templates are set before this code.
	 * @return bool Whether they are set after it, on every path. Setting them in a block, or in
	 *              a statement after an if or loop, does not count once that part has ended.
	 */
	public function follow(array $tokens, bool $loaded = false, string $where = "exec.php"): bool {
		$outer = [];
		$setAtEnd = false;
		$setAtReturns = true;
		$single = []; // Statements without braces after an if or loop: [depth, state before]
		$calls = []; // Index of the closing bracket => function. Arguments run before the call.
		for ($i = 0; $i < count($tokens); $i++) {
			[$type, $text] = $tokens[$i];
			$next = $tokens[$i + 1][1] ?? "";
			if (isset($calls[$i])) $loaded = $this->call($calls[$i], $loaded);
			if ($type === T_RETURN) $setAtReturns = $setAtReturns && $loaded;
			if (in_array($type, [T_IF, T_ELSEIF, T_ELSE, T_WHILE, T_FOR, T_FOREACH], true)) {
				$body = $type === T_ELSE ? $i + 1 : self::after($tokens, $i + 1);
				if (!in_array($tokens[$body][1] ?? ";", ["{", ";", "if"], true)) $single[] = [count($outer), $loaded];
			}
			if ($text === "{" || $text === "\${") {
				$outer[] = $loaded;
			} elseif ($text === "}") {
				$loaded = array_pop($outer);
			} elseif ($text === ";") {
				if ($setAtEnd) $loaded = true;
				$setAtEnd = false;
				while ($single && end($single)[0] === count($outer)) $loaded = array_pop($single)[1];
			} elseif ($type === T_VARIABLE && $text === '$GLOBALS') {
				$key = $next === "[" ? $tokens[$i + 2] : [0, "", 0];
				$literal = $key[0] === T_CONSTANT_ENCAPSED_STRING && ($tokens[$i + 3][1] ?? "") === "]";
				if ($literal && trim($key[1], "'\"") !== "templates") continue;
				if ($literal && ($tokens[$i + 4][1] ?? "") === "=" && ($tokens[$i + 5][1] ?? "") !== "&") {
					$setAtEnd = true; // The right side runs first
				} elseif ($literal && ($tokens[$i - 2][0] ?? 0) === T_UNSET) {
					$loaded = false;
				} elseif (!$loaded) {
					$this->reads[] = "$where line {$tokens[$i][2]}";
				}
			} elseif ($text === '$templates' && $where === "exec.php") {
				if (!$loaded) $this->reads[] = "$where line {$tokens[$i][2]}"; // Main code: this is the global itself
			} elseif ($type === T_GLOBAL) {
				for ($j = $i + 1; $tokens[$j][1] !== ";"; $j++) {
					if ($tokens[$j][1] === '$templates' && !$loaded) $this->reads[] = "$where line {$tokens[$j][2]}";
				}
			} else {
				$name = strtolower(trim($text, "\\'\""));
				if (in_array($type, [T_STRING, T_NAME_FULLY_QUALIFIED], true) && $next === "(") {
					$calls[self::after($tokens, $i + 1) - 1] = $name;
				} elseif ($type === T_CONSTANT_ENCAPSED_STRING && ($tokens[$i - 1][1] ?? "") !== "[") {
					// A callback, such as usort($list, "mySort")
					$loaded = $this->call($name, $loaded);
				}
			}
		}
		return $loaded && $setAtReturns;
	}

	private function call(string $name, bool $loaded): bool {
		if (in_array($name, self::LOADERS, true)) return true;
		if ($name === "caloadglobals" || !isset($this->functions[$name])) return $loaded;
		$key = $name . ($loaded ? "+" : "-");
		if (isset($this->active[$key])) return $loaded; // Recursion
		$this->active[$key] = true;
		$this->followed[$name] = true;
		// The same method name can exist in several classes: all of them have to be safe.
		$after = true;
		foreach ($this->functions[$name] as $body) $after = $this->follow($body, $loaded, $name) && $after;
		unset($this->active[$key]);
		return $after;
	}
}

/** The code of each action in the main switch: label => tokens. */
function switchCases(array $tokens): array {
	$cases = [];
	$labels = [];
	$fallsThrough = false;
	for ($i = 0, $depth = 0; $i < count($tokens); $i++) {
		$text = $tokens[$i][1];
		if ($text === "{" || $text === "\${") $depth++;
		if ($text === "}") $depth--;
		if ($depth === 1 && in_array($tokens[$i][0], [T_CASE, T_DEFAULT], true)) {
			if (!$fallsThrough) $labels = [];
			$labels[] = $tokens[$i][0] === T_CASE ? trim($tokens[$i + 1][1], "'\"") : "default";
			$cases[end($labels)] = [];
			$fallsThrough = true;
			$i += $tokens[$i][0] === T_CASE ? 2 : 1;
			continue;
		}
		if ($depth === 1 && $tokens[$i][0] === T_BREAK) $fallsThrough = false;
		if ($depth >= 1 && $labels) foreach ($labels as $label) $cases[$label][] = $tokens[$i];
	}
	return $cases;
}

/** Reads found in a small example. */
function readsIn(string $functions, string $code): int {
	$use = new TemplateUse();
	$use->add("<?php $functions");
	$use->follow(TemplateUse::tokens("<?php $code"));
	return count($use->reads);
}

echo "The check itself\n";
eq("direct read is found", 1, readsIn("", 'echo count($GLOBALS["templates"]);'));
eq("reference is found", 1, readsIn("", '$t = &$GLOBALS[\'templates\'];'));
eq("read in a called function is found", 1, readsIn('function a() { b(); } function b() { return $GLOBALS["templates"]; }', 'a();'));
eq("read in a class method is found", 1, readsIn('class C { static function m() { return $GLOBALS["templates"]; } }', 'C::m();'));
eq("read in a callback is found", 1, readsIn('function a() { global $templates; }', 'usort($x, "a");'));
eq("read through a variable key is found", 1, readsIn("", 'echo $GLOBALS[$key];'));
eq("read after a load is fine", 0, readsIn("", 'getGlobals(); echo $GLOBALS["templates"];'));
eq("read after setting is fine", 0, readsIn("", '$GLOBALS["templates"] = []; echo $GLOBALS["templates"];'));
eq("read while setting is found", 1, readsIn("", '$GLOBALS["templates"] = a($GLOBALS["templates"]);'));
eq("read after unset is found", 1, readsIn("", 'getGlobals(); unset($GLOBALS["templates"]); echo $GLOBALS["templates"];'));
eq("read after a load in only one branch is found", 1, readsIn("", 'if ($x) { getGlobals(); } echo $GLOBALS["templates"];'));
eq("read after a load in a one-line branch is found", 1, readsIn("", 'if ($x) getGlobals(); echo $GLOBALS["templates"];'));
eq("read after a function that can return early is found", 1, readsIn('function a() { if ($x) return; getGlobals(); }', 'a(); echo $GLOBALS["templates"];'));
eq("read after a function that always loads is fine", 0, readsIn('function a() { if ($x) foo(); getGlobals(); return 1; }', 'a(); echo $GLOBALS["templates"];'));
eq("read in an argument of a loader is found", 1, readsIn('function a($x) { getGlobals(); }', 'a($GLOBALS["templates"]);'));
eq("plain variable in the main code is found", 1, readsIn("", 'echo count($templates);'));
eq("local variable in a function is fine", 0, readsIn('function a() { $templates = []; return $templates; }', 'a();'));
eq("other globals are fine", 0, readsIn("", 'echo $GLOBALS["caSettings"]["dev"];'));

echo "What exec.php loads\n";
$loaded = [];
function getGlobals() { $GLOBALS['loaded'][] = "templates"; }
function getSettings() { $GLOBALS['loaded'][] = "settings"; }
caTestLoadFunctions("include/exec.php", ["caLoadGlobals"]);
function loadedFor(string $action): string {
	$GLOBALS['loaded'] = [];
	caLoadGlobals($action);
	return implode(",", $GLOBALS['loaded']);
}

$pluginDir = dirname(__DIR__) . "/source/community.applications/usr/local/emhttp/plugins/community.applications";
$files = array_merge(glob("$pluginDir/include/*.php"), glob("$pluginDir/skins/Narrow/*.php"));
$newUse = function () use ($files, $pluginDir): TemplateUse {
	$use = new TemplateUse();
	foreach ($files as $file) {
		if (basename($file) !== "_ide_stubs.php") $use->add(file_get_contents($file));
	}
	return $use;
};
$main = (new TemplateUse())->add(file_get_contents("$pluginDir/include/exec.php"));
$text = array_column($main, 1);
$switch = array_search("switch", $text, true);
$beforeSwitch = array_slice($main, 0, $switch);
$cases = switchCases(array_slice($main, $switch));
ok("actions were found in the switch", count($cases) > 50 && isset($cases['get_content'], $cases['default']), count($cases) . " found");

$listed = array_values(array_filter(array_keys($cases), fn($action) => loadedFor($action) === "settings"));
preg_match('/\$withoutTemplates = \[(.*?)\];/s', file_get_contents("$pluginDir/include/exec.php"), $list);
eq("every listed action exists", count($listed), preg_match_all("/'\w+'/", $list[1] ?? ""));
ok("the list is not empty", count($listed) > 0);
foreach (array_diff(array_keys($cases), $listed) as $action) {
	if (loadedFor($action) !== "templates") ok("$action loads the templates", false, loadedFor($action));
}
foreach (["get_content", "previous_apps", "createXML", "", "Force_Update", "noSuchAction", "0"] as $action) {
	eq("action '$action' loads the templates", "templates", loadedFor($action));
}

$source = file_get_contents("$pluginDir/include/exec.php");
$call = strpos($source, "\ncaLoadGlobals(\$_POST['action']);");
$normalised = strpos($source, "\n\$_POST['action'] = (string)\$_POST['action'];");
ok("the action is a string before it is used", $call && $normalised && $normalised < $call);
eq("nothing else in the main code loads the templates", 0, count(array_filter($main, fn($t) => in_array(strtolower($t[1]), ["getglobals", "getfullglobals"], true))));

echo "Listed actions\n";
foreach ($listed as $action) {
	$use = $newUse();
	$use->follow(TemplateUse::tokens("<?php getSettings();")); // What caLoadGlobals() runs for these actions
	$use->follow($beforeSwitch);
	$use->follow($cases[$action]);
	eq("$action does not read the templates before setting them", [], $use->reads);
}

// Proof that the check follows real code: these are known to read the templates.
foreach (["get_categories", "populateAutoComplete", "pinnedApps", "feedHasFeatured", "showInApps"] as $action) {
	$use = $newUse();
	$use->follow($cases[$action]);
	ok("$action is seen to read the templates", count($use->reads) > 0);
}
$use = $newUse();
$use->follow($cases['force_update']);
ok("force_update is followed to the end", isset($use->followed['force_update_locked'], $use->followed['moderatetemplates'], $use->followed['buildupdatescript']));
$use = $newUse();
$use->follow($cases['hydrateFullFeed']);
ok("hydrateFullFeed is followed to the end", isset($use->followed['publishfullfeed'], $use->followed['processapplicationfeed'], $use->followed['moderatetemplates']));

suite_done();
