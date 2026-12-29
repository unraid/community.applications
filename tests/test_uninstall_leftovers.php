<?php
// Run with: php tests/test_uninstall_leftovers.php
// Uninstalling CA deletes the files that it made outside its own folder, and nothing else.
require_once __DIR__.'/lib.php';
$dir = sys_get_temp_dir().'/ca-uninstall-test-'.bin2hex(random_bytes(6));

try {
	$installer = simplexml_load_file(dirname(__DIR__).'/plugins/community.applications.plg', null, LIBXML_NOENT);
	$script = '';
	foreach ($installer->FILE as $file) {
		if ((string)$file['Method'] === 'remove') $script .= str_replace("\r", '', (string)$file->INLINE);
	}
	// Only the lines that delete temporary files, with every path moved into the test folder
	preg_match_all('~^rm -r?f (?:/(?:tmp|var/run|usr/local/emhttp)/[\w.*-]+(?: |$))+$~m', $script, $match);
	$commands = preg_replace('~ /~', " $dir/", implode("\n", $match[0]));

	// Every path in /tmp that CA has a name for, so one that is added later is tested too
	$source = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/paths.php');
	preg_match_all('~"(/tmp/[^/"]+)~', $source, $match);
	$paths = array_diff(array_unique(str_replace('$CA', 'community.applications', $match[1])), ['/tmp/plugins']); // that one belongs to Unraid
	ok('paths.php has the paths of CA', in_array('/tmp/caInstallLogs', $paths) && in_array('/tmp/community.applications', $paths));
	array_push($paths, '/tmp/ca_gettingTemplates.lock', '/tmp/ca_memoryLimit.json', '/tmp/ca_memoryLimit1.log', '/tmp/ca_notices', '/tmp/ca-logdl-1', '/tmp/ca-logdl-1.zip',
		'/var/run/caLiveStats_0123.lock', '/usr/local/emhttp/CA-Logging-20261229-1002.zip');
	$others = ['/tmp/plugins', '/tmp/ca_other', '/tmp/ca-other', '/var/run/other.lock', '/usr/local/emhttp/other.zip'];

	foreach (['tmp', 'var/run', 'usr/local/emhttp'] as $folder) mkdir("$dir/$folder", 0700, true);
	foreach (array_merge($paths, $others) as $path) touch($dir.$path);
	foreach (['/tmp/community.applications', '/tmp/caInstallLogs', '/tmp/CA_logs'] as $folder) {
		unlink($dir.$folder);
		mkdir($dir.$folder);
		touch("$dir$folder/file");
	}
	exec('bash -c '.escapeshellarg($commands).' 2>&1', $output, $code);
	eq('the commands end without an error', [0, []], [$code, $output]);
	foreach ($paths as $path) ok("$path is deleted", !file_exists($dir.$path));
	foreach ($others as $path) ok("$path is kept", file_exists($dir.$path));
} finally {
	exec('rm -rf '.escapeshellarg($dir));
}
suite_done();
