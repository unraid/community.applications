<?php
// Run with: php tests/test_install_log_loading.php
// Which pages get the script and styles of the Install Logs popup.
$page = file_get_contents(__DIR__ . '/../source/community.applications/usr/local/emhttp/plugins/community.applications/ca_captureInstallLogs.page');
$body = explode("\n---\n", $page, 2)[1];
$logs = sys_get_temp_dir() . '/ca-install-log-loading-' . getmypid();
mkdir($logs);
$body = str_replace("glob('/tmp/caInstallLogs/", "glob('$logs/", $body, $replaced);
$body = preg_replace('/<\?(?!php|=)/', '<?php ', $body);
function autov($file) { echo $file; }
$failed = $replaced === 2 ? 0 : 1;
function check($name, $expected, $actual) {
	global $failed;
	if ($expected !== $actual) $failed++;
	echo $expected === $actual ? "  ✓ $name\n" : "  ✗ $name: got " . json_encode($actual) . "\n";
}
// [popup files are loaded, header button is hidden]
function render($uri) {
	$_SERVER['REQUEST_URI'] = $uri;
	ob_start();
	eval('?>' . $GLOBALS['body']);
	$html = ob_get_clean();
	$script = strpos($html, '<script src=') !== false;
	if ($script !== (strpos($html, '<link type=') !== false)) return 'only one of the two files';
	return [$script, strpos($html, '<style id="caInstallLogsHeaderButtonHidden">') !== false];
}
foreach (['/Dashboard', '/Docker/AddContainer?x=/Apps', '/AppsOther', '/Main/Apps'] as $uri) check("no logs, $uri: nothing is loaded", [false, true], render($uri));
foreach (['/Apps', '/Apps/', '/Apps?x=1', '/Apps/AddContainer'] as $uri) check("no logs, $uri: CA has the popup", [true, true], render($uri));
touch("$logs/a.json");
foreach (['/Dashboard', '/Apps'] as $uri) check("a log, $uri: the popup and the button", [true, false], render($uri));
unlink("$logs/a.json");
rmdir($logs);
echo $failed ? "Failed: $failed\n" : "PASS\n";
exit($failed ? 1 : 0);
