<?php
/* Exercise createXML's missing network fallback and the notice it hands to AddContainer. */
require_once __DIR__ . '/lib.php';

class DockerUtil {
	public static function custom() { return ['br0', 'mynet']; }
}
class TestDockerClient {
	public function getDockerContainers() { return [['Name' => 'gluetun']]; }
}
$DockerClient = new TestDockerClient();
if (!function_exists('tr')) {
	function tr($string) { return $string; }
}

$source = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/exec.php');
preg_match('/^\t\tif \( isset\(\$template\[\'Networking\'\]\[\'Mode\'\]\).*?^\t\t\}/ms', $source, $match);
ok('network fallback exists', isset($match[0]));
$fallback = $match[0];

function runFallback($fallback, $template) {
	global $DockerClient;
	eval($fallback);
	return [$template['Network'] ?? null, json_decode($portAdjustMessage ?? 'null', true)];
}

$expected = 'br0';
[$network, $note] = runFallback($fallback, ['Network' => 'ca-test-missing']);
eq('a missing network is replaced', $expected, $network);
eq('the notice has a title', 'Network changed', $note['title'] ?? null);
eq('the notice names both networks', "Network <strong>ca-test-missing</strong> is not available on this server. Changed to <strong>$expected</strong>.", $note['text'] ?? null);

[$network, $note] = runFallback($fallback, ['Networking' => ['Mode' => 'ca-test-missing']]);
eq('a missing v1 network is replaced', $expected, $network);
ok('a missing v1 network is reported', strpos($note['text'] ?? '', 'ca-test-missing') !== false);

[$network, $note] = runFallback($fallback, ['Network' => 'container:missing']);
eq('the network of a missing container is replaced', $expected, $network);
eq('the notice names the missing container', "This app uses the network of container <strong>missing</strong>, which is not installed. Network changed to <strong>$expected</strong>. To share its network, install that container first.", $note['text'] ?? null);

[, $note] = runFallback($fallback, ['Network' => '<img src=x>']);
ok('the network name is escaped', strpos($note['text'] ?? '', '&lt;img src=x&gt;') !== false);

foreach (['bridge', 'host', 'none', 'mynet', 'container:gluetun', ''] as $name) {
	eq("no change or notice for '$name'", [$name, null], runFallback($fallback, ['Network' => $name]));
}
eq('no notice without a network', [null, null], runFallback($fallback, []));

/* A port notice must not replace the network notice. */
preg_match('/^\t\t\tif \( \$lines \)\n\t\t\t\t\$portAdjustMessage = json_encode\(\[.*?^\t\t\t\t\]\);/ms', $source, $match);
ok('port notice exists', isset($match[0]));
function runPortNotice($portNotice, $networkNote) {
	$lines = ['port line'];
	eval($portNotice);
	return json_decode($portAdjustMessage, true);
}
eq('both changes are shown', ['title' => 'Network and ports changed', 'text' => 'network line<br><br>port line'], runPortNotice($match[0], 'network line'));
eq('a port change alone is unchanged', ['title' => 'Conflicting ports adjusted', 'text' => 'port line'], runPortNotice($match[0], null));

suite_done();
