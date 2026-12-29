<?php
/* Makes the PHP tests say what they are doing: what each check tests, the condition as written in
   the test, where it is, and whether it passed.

   lib.php builds ok() and eq() on this. Tests that define their own stubs cannot load lib.php, so
   they use this file directly:
     CATest::must("name", $cond);              // throws when it fails
     CATest::mustEq("name", $expected, $actual);

   Everything goes straight to STDOUT, so output buffers in a test never catch it and it does not
   count as output that stops header(). A test that printed a FAIL never ends with exit code 0,
   unless a shutdown function of its own calls exit, so do not do that in a test. */

class CATest {
	public static int $passed = 0;
	public static int $failed = 0;
	public static array $failures = [];
	/* Functions in tests that only pass their arguments on to a check. The place reported is their caller. */
	public static array $helpers = ['ok', 'eq', 'check', 'verify', 'same', 'badgeAssertContains', 'badgeAssertNotContains', 'expectPluginIdentity'];
	private static bool $finished = false;
	private static array $tokens = [];
	private static array $notes = [];
	private static array $lastLine = [];
	private static int $headerEnd = 0;

	public static function say(string $text): void { fwrite(STDOUT, "$text\n"); }

	/** A value on one line, cut off when it is long. */
	public static function show($value, int $limit = 200): string {
		$text = is_string($value) || is_scalar($value) || $value === null
			? var_export($value, true)
			: (json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) ?: gettype($value));
		$text = str_replace(["\r", "\n", "\t"], ['\r', '\n', '\t'], $text);
		return strlen($text) > $limit ? mb_strcut($text, 0, $limit, 'UTF-8') . "… (shortened)" : $text;
	}

	/** Where the check is in the test: [file, line, name of the function called there]. */
	private static function site(): array {
		$site = ['', 0, ''];
		foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
			$name = basename(str_replace('\\', '/', $frame['function']));
			$isCheck = ($frame['class'] ?? '') === self::class || in_array($name, self::$helpers, true);
			if (!$isCheck) break;
			if (isset($frame['file']) && !in_array(basename($frame['file']), ['lib.php', 'chatty.php'], true)) $site = [$frame['file'], $frame['line'], $name];
		}
		return $site;
	}

	/** The arguments of the call at this place, as written in the test. Empty when it is not certain which call it is. */
	private static function arguments(string $file, int $line, string $name, string $label): array {
		if (!is_file($file)) return [];
		$tokens = self::$tokens[$file] ??= PhpToken::tokenize(file_get_contents($file));
		$calls = [];
		foreach ($tokens as $i => $token) {
			if ($token->line !== $line || !in_array(ltrim($token->text, '\\'), [$name], true) || ($tokens[$i + 1]->text ?? '') !== '(') continue;
			$depth = 0;
			$args = [''];
			for ($j = $i + 1; isset($tokens[$j]); $j++) {
				$text = $tokens[$j]->text;
				if ($tokens[$j]->is([T_COMMENT, T_DOC_COMMENT])) continue;
				if (in_array($text, [')', ']', '}'], true) && --$depth === 0) break;
				if ($text === ',' && $depth === 1) $args[] = '';
				elseif ($depth > 0) $args[count($args) - 1] .= $text;
				if (in_array($text, ['(', '[', '{', '${', '#['], true) || $tokens[$j]->is(T_CURLY_OPEN)) $depth++;
			}
			$calls[] = array_values(array_filter(array_map(fn($arg) => trim(preg_replace('/\s*\n\s*/', ' ', $arg)), $args), 'strlen'));
		}
		if (count($calls) > 1) {
			$calls = array_values(array_filter($calls, fn($args) => array_filter($args, fn($arg) => trim($arg, "'\"") === $label)));
		}
		return count($calls) === 1 ? $calls[0] : [];
	}

	/** Print the comment that introduces the lines leading up to a check, once. */
	private static function introduce(string $file, int $line): void {
		if (!is_file($file)) return;
		$tokens = self::$tokens[$file] ??= PhpToken::tokenize(file_get_contents($file));
		$previous = self::$lastLine[$file] ?? 0;
		self::$lastLine[$file] = $line;
		$from = max($previous < $line ? $previous : 0, $line - 15);
		$found = null;
		$lines = null;
		foreach ($tokens as $i => $token) {
			if ($token->line >= $line) break;
			if ($token->line <= max($from, $file === realpath($_SERVER['argv'][0] ?? '') ? self::$headerEnd : 0) || !$token->is([T_COMMENT, T_DOC_COMMENT])) continue;
			$before = $tokens[$i - 1] ?? null;
			// Only comments on a line of their own.
			$lines ??= file($file);
			if (!preg_match('~^\s*(//|/\*|#)~', $lines[$token->line - 1])) continue;
			$joins = $found && $token->line === $found[1] + 1 && str_starts_with($token->text, '//');
			$found = [$joins ? $found[0] . ' ' . $token->text : $token->text, $token->line];
		}
		if (!$found || isset(self::$notes["$file:$found[1]"]) || str_contains($found[0], 'Run with:')) return;
		self::$notes["$file:$found[1]"] = true;
		self::say("\n  # " . self::plain($found[0]));
	}

	private static function plain(string $comment): string {
		return trim(preg_replace(['~//|/\*+|\*/|^\s*\*~m', '/\s+/'], ['', ' '], $comment));
	}

	/** Say what is about to be judged. */
	private static function announce(string $label): void {
		[$file, $line, $name] = self::site();
		self::introduce($file, $line);
		self::say("  → Testing: " . str_replace("\n", '\n', $label));
		$args = self::arguments($file, $line, $name, $label);
		// ok(name, condition) and eq(name, expected, actual). Other helpers are shown as they are called.
		if (in_array($name, ['ok', 'must'], true)) $code = $args[1] ?? '';
		elseif (in_array($name, ['eq', 'mustEq'], true)) $code = isset($args[2]) ? "$args[2] should equal $args[1]" : '';
		else $code = implode(', ', array_filter($args, fn($arg) => trim($arg, "'\"") !== $label));
		if (strlen($code) > 240) $code = mb_strcut($code, 0, 240, 'UTF-8') . '…';
		if ($line) self::say("      check: " . ($code === '' ? '' : "$code  ") . "(" . basename($file) . ":$line)");
	}

	private static function result(string $label, bool $cond, string $detail, string $got = ''): bool {
		if ($cond) {
			self::$passed++;
			self::say("    ✓ PASS" . ($got === '' ? '' : " — $got"));
		} else {
			self::$failed++;
			self::$failures[] = $detail === '' ? $label : "$label — $detail";
			self::say("    ✗ FAIL: $label" . ($detail === '' ? '' : " — $detail"));
		}
		return $cond;
	}

	public static function ok(string $name, bool $cond, string $detail = ""): bool {
		self::announce($name);
		return self::result($name, $cond, $detail);
	}

	public static function eq(string $name, $expected, $actual): bool {
		self::announce($name);
		return self::result($name, $expected === $actual, "expected " . var_export($expected, true) . ", got " . var_export($actual, true), "got " . self::show($actual));
	}

	/** Like ok(), but a failure ends the test, because what follows depends on it. */
	public static function must(string $name, bool $cond, string $detail = ""): void {
		if (!self::ok($name, $cond, $detail)) throw new RuntimeException($detail === '' ? $name : "$name — $detail");
	}

	/** Like eq(), but a failure ends the test, because what follows depends on it. */
	public static function mustEq(string $name, $expected, $actual): void {
		if (!self::eq($name, $expected, $actual)) throw new RuntimeException($name);
	}

	public static function start(): void {
		$file = $_SERVER['argv'][0] ?? '';
		$about = '';
		if (is_file($file)) {
			foreach (PhpToken::tokenize(file_get_contents($file)) as $token) {
				if ($token->is([T_COMMENT, T_DOC_COMMENT])) {
					$about .= ' ' . preg_replace('/Run with:.*/', '', $token->text);
					self::$headerEnd = $token->line;
				}
				elseif (!$token->is([T_OPEN_TAG, T_WHITESPACE])) break;
			}
		}
		$about = self::plain($about);
		self::say("━━ " . basename($file) . ($about === '' ? '' : "\n   $about") . "\n");
		$pid = getmypid();
		register_shutdown_function(function () use ($pid) {
			if (getmypid() !== $pid) return;
			if (!self::$finished) {
				$error = error_get_last();
				self::summary($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true));
			}
			// Registered now, so it runs after the shutdown functions of the test, where a check can still fail.
			register_shutdown_function(function () {
				if (self::$failed) exit(1);
			});
		});
	}

	public static function summary(bool $early = false): int {
		self::$finished = true;
		self::say("\n━━ " . basename($_SERVER['argv'][0] ?? 'test') . " finished: " . self::$passed . " checks passed, " . self::$failed . " failed" . ($early ? ". The test stopped early because of an error" : ""));
		return self::$failed > 0 ? 1 : 0;
	}
}

CATest::start();
