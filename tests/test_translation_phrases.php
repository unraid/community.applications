<?php
// Run with: php tests/test_translation_phrases.php
// A phrase is the left side of its line in the language files. Unraid cannot read a language file
// that has a $ on the left, and then shows all of its phrases in English. Write %s in the code. The
// language file can have %1$s on the right.
require_once __DIR__.'/lib.php';
$root = dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications';
$calls = 0;
$wrong = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
	if (!preg_match('/\.(php|page|html|js)$/D', $file->getFilename())) continue;
	preg_match_all('/(?<![\w$])(?<!->)(?:tr|_)\(\s*("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')/', file_get_contents($file->getPathname()), $matches);
	$calls += count($matches[1]);
	foreach ($matches[1] as $phrase) if (preg_match('/%\d+\\\\?\$/', $phrase)) $wrong[] = $file->getFilename().": $phrase";
}
ok('the translated phrases are found', $calls > 800);
eq('no translated phrase has a numbered placeholder such as %1$s', [], $wrong);
suite_done();
