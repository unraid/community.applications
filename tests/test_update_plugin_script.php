<?php
/* Runs scripts/updatePlugin with stand-ins for Unraid's includes and commands. */
require_once __DIR__.'/lib.php';
$script = dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/scripts/updatePlugin';
$dir = sys_get_temp_dir().'/ca-update-script-'.getmypid();
$files = [
	'prepend.php' => '<?php $docroot = '.var_export($dir, true).';',
	'plugins/community.applications/include/paths.php' => '',
	'plugins/dynamix.plugin.manager/include/PluginHelpers.php' => '',
	'plugins/dynamix/include/publish.php' => '<?php function publish($channel, $message) { echo json_encode([$channel, $message]),"\n"; }',
	'plugins/community.applications/include/helpers.php' => '<?php function caUpdatePlugin($name, $run, $write) { return ! $run("plugin update ".escapeshellarg($name)); }',
	'bin/plugin' => "#!/bin/sh\nprintf 'p %s\\r100%%\\rdone\\n' \"\$2\"\n[ \"\$2\" != bad.plg ]\n",
	'bin/language' => "#!/bin/sh\nprintf 'language %s %s' \"\$1\" \"\$2\"\n",
];
foreach ($files as $name => $contents) {
	if (!is_dir(dirname("$dir/$name"))) mkdir(dirname("$dir/$name"), 0777, true);
	file_put_contents("$dir/$name", $contents);
}
chmod("$dir/bin/plugin", 0755);
chmod("$dir/bin/language", 0755);

function runScript(string ...$args): array {
	global $script, $dir;
	$command = array_merge([PHP_BINARY, '-d', 'short_open_tag=1', '-d', "auto_prepend_file=$dir/prepend.php", $script], $args);
	exec('PATH='.escapeshellarg("$dir/bin:".getenv('PATH')).' '.implode(' ', array_map('escapeshellarg', $command)), $output, $exit);
	return [$exit, $output];
}
$messages = fn(array $output) => array_map(fn($line) => json_decode($line, true)[1] ?? $line, $output);

try {
	[$exit, $output] = runScript('/tmp/one.plg*de_DE*', 'nchan');
	eq('all updated', 0, $exit);
	eq('progress is sent at each CR, and _DONE_ is cleared', ["p one.plg\r", "100%\r", "done\n", "\n", 'language update de_DE', "\n", '_DONE_', ''],
		$messages(array_values(array_filter($output, fn($line) => $line !== '' && $line[0] === '['))));
	[$exit, $output] = runScript('bad.plg*two.plg*', 'nchan');
	eq('one failure is reported', 1, $exit);
	ok('the rest still update', in_array("p two.plg\r", $messages($output), true));
	[$exit, $output] = runScript('one.plg');
	ok('console output has no _DONE_', $exit === 0 && strpos(implode("\n", $output), '_DONE_') === false);
} finally {
	exec('rm -rf '.escapeshellarg($dir));
}
suite_done();
