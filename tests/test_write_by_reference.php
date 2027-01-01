<?php
/* writeJsonFile(), ca_file_put_contents() and writeGlobals() take their data by
   reference. PHP stops with a fatal error when a caller passes a literal, and logs a
   notice for a function result, so every caller must pass a variable. */
require_once __DIR__.'/chatty.php';
$plugin = dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications';
$position = ['writeJsonFile'=>1, 'ca_file_put_contents'=>1, 'writeGlobals'=>0];
$calls = 0;
$wrong = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($plugin, FilesystemIterator::SKIP_DOTS)) as $file) {
	if (!preg_match('/\.(php|page|html)$/', $file->getFilename())) continue;
	/* Some files open with a short tag, which the command line PHP can have turned off. */
	$source = preg_replace('/<\?(?!php|=|xml)/i', '<?php ', file_get_contents($file->getPathname()));
	$tokens = token_get_all($source);
	$previous = null;
	foreach ($tokens as $i => $token) {
		$isCall = is_array($token) && $token[0] === T_STRING && isset($position[$token[1]]) && $previous !== T_FUNCTION;
		if (!is_array($token) || $token[0] !== T_WHITESPACE) $previous = is_array($token) ? $token[0] : $token;
		if (!$isCall) continue;
		$arguments = [''];
		$depth = 0;
		for ($j = $i + 1; isset($tokens[$j]); $j++) {
			$text = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
			if (in_array($text, ['(', '[', '{'], true) && ++$depth === 1) continue;
			if (in_array($text, [')', ']', '}'], true) && --$depth === 0) break;
			if ($text === ',' && $depth === 1) $arguments[] = '';
			else $arguments[count($arguments) - 1] .= $text;
		}
		$calls++;
		$argument = trim($arguments[$position[$token[1]]] ?? '');
		if (!preg_match('/^\$\w+(\[[^\]]*\])*$/', $argument)) $wrong[] = $file->getFilename().":{$token[2]} {$token[1]}($argument)";
	}
}
CATest::must('The callers were found', $calls > 40, "$calls calls");
CATest::mustEq('Every caller passes a variable', [], $wrong);
