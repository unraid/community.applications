<?php
/* Exercise createXML's missing network fallback and the notice it hands to AddContainer. */
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/load_functions.php';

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
caTestLoadFunctions('include/helpers.php', ['caMissingNetworkNote', 'caTemplateNetwork', 'caExtraParameter', 'caInstallNetwork', 'caExtraNetworkNote', 'startsWith']);

$source = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/exec.php');
preg_match('/^\t\tif \( isset\(\$template\[\'Networking\'\]\[\'Mode\'\]\).*?(?=^\/\/ Handle paths)/ms', $source, $match);
ok('network fallback exists', isset($match[0]));
$fallback = $match[0];

function runFallback($fallback, $template) {
	eval($fallback);
	$GLOBALS['offered'] = $missingNetwork ?? null;
	return [$template['Network'] ?? null, $portAdjustMessage ?? null];
}

$expected = 'br0';
[$network, $note] = runFallback($fallback, ['Network' => 'ca-test-missing']);
eq('a missing network is replaced', $expected, $network);
eq('the notice has a title', 'Network changed', $note['title'] ?? null);
eq('the notice names both networks', "Network <strong>ca-test-missing</strong> is not available on this server. Network changed to <strong>$expected</strong>.", $note['text'] ?? null);

[$network, $note] = runFallback($fallback, ['Networking' => ['Mode' => 'ca-test-missing']]);
eq('a missing v1 network is replaced', $expected, $network);
ok('a missing v1 network is reported', strpos($note['text'] ?? '', 'ca-test-missing') !== false);

eq('the v1 network is used when Network is empty', $expected, runFallback($fallback, ['Network' => '', 'Networking' => ['Mode' => 'ca-test-missing']])[0]);

[$network, $note] = runFallback($fallback, ['Network' => 'container:missing']);
eq('the network of a missing container is replaced', $expected, $network);
eq('the notice names the missing container', "This app uses the network of container <strong>missing</strong>, which is not installed. To share its network, install that container first. Network changed to <strong>$expected</strong>.", $note['text'] ?? null);

[, $note] = runFallback($fallback, ['Network' => '<img src=x>']);
ok('the network name is escaped', strpos($note['text'] ?? '', '&lt;img src=x&gt;') !== false);

foreach (['bridge', 'host', 'none', 'mynet', 'container:gluetun', ''] as $name) {
	eq("no change or notice for '$name'", [$name, null], runFallback($fallback, ['Network' => $name]));
}
eq('no notice without a network', [null, null], runFallback($fallback, []));

/* Docker uses the network in the extra parameters instead of the template's own. */
$extra = ' is set in Extra Parameters. To use another network, change it there.';
$extraNotice = ['title' => 'Network not available', 'text' => "Network <strong>gone</strong> is not available on this server. This network$extra"];
eq('a missing network in the extra parameters is reported', ['bridge', $extraNotice], runFallback($fallback, ['Network' => 'bridge', 'ExtraParams' => '--network=gone']));
eq('it is reported without a network of its own', [null, $extraNotice], runFallback($fallback, ['ExtraParams' => '--net gone']));
eq('it replaces the notice about the network Docker ignores', ['br0', $extraNotice], runFallback($fallback, ['Network' => 'other', 'ExtraParams' => '--net=gone']));
eq('creating the ignored network is not offered', null, $GLOBALS['offered']);
eq('a missing container in the extra parameters is reported', "This app uses the network of container <strong>vpn</strong>, which is not installed. To share its network, install that container first. This network$extra", runFallback($fallback, ['Network' => 'none', 'ExtraParams' => '--net=container:vpn'])[1]['text'] ?? null);
foreach (['--network=mynet', '--net=container:gluetun', '--net=host', '--restart=always'] as $params)
	eq("no notice for '$params'", ['none', null], runFallback($fallback, ['Network' => 'none', 'ExtraParams' => $params]));

foreach (['proxynet', 'container:gone'] as $name) {
	eq("no notice about '$name' when the network in the extra parameters works", ['br0', null], runFallback($fallback, ['Network' => $name, 'ExtraParams' => '--network=mynet']));
	eq("no offer to create '$name' either", null, $GLOBALS['offered']);
}

/* A port notice must not replace the network notice. */
preg_match('/^\t\t\tif \( \$lines \)\n\t\t\t\t\$portAdjustMessage = \[.*?^\t\t\t\t\];/ms', $source, $match);
ok('port notice exists', isset($match[0]));
function runPortNotice($portNotice, $networkNote, $extraNetworkNote = '') {
	$lines = ['port line'];
	eval($portNotice);
	return $portAdjustMessage;
}
eq('both changes are shown', ['title' => 'Network and ports changed', 'text' => 'network line<br><br>port line'], runPortNotice($match[0], 'network line'));
eq('the title does not claim a change to the extra parameters', ['title' => 'Conflicting ports adjusted', 'text' => 'network line<br><br>port line'], runPortNotice($match[0], 'network line', 'network line'));
eq('a port change alone is unchanged', ['title' => 'Conflicting ports adjusted', 'text' => 'port line'], runPortNotice($match[0], null));

/* Reinstalling a saved template warns about the network, but never changes the template. */
function readXmlFile() { return $GLOBALS['stored']; }
function getPortsInUse() { return []; }
function getAllInfo() { return []; }
function getStoppedBridgePorts() { return []; }
function findTemplatePortConflicts() { return $GLOBALS['conflicts']; }
preg_match('/^\t\} elseif \( \$type === "user" \) \{\n(.*?)^\t\}/ms', $source, $match);
$match[0] = $match[1] ?? null;
ok('reinstall check exists', isset($match[0]));
function runReinstall($check, $stored, $conflicts = [], $adjustPorts = 'yes') {
	$GLOBALS['stored'] = $stored;
	$GLOBALS['conflicts'] = $conflicts;
	$GLOBALS['caSettings']['adjustPorts'] = $adjustPorts;
	$xmlFile = '';
	eval($check);
	$GLOBALS['offered'] = $missingNetwork ?? null;
	return $portAdjustMessage ?? null;
}
function caCanCreateNetwork($network) { return $network === 'proxynet'; }
$conflict = [['port' => 8080, 'label' => '']];
$networkText = 'Network <strong>gone</strong> is not available on this server. Choose another network before you click Apply.';
$portText = 'port <strong>8080</strong><br><br>These ports were not automatically adjusted.';
$networkOnly = ['title' => 'Network not available', 'text' => $networkText];
eq('reinstall warns about a missing network', $networkOnly, runReinstall($match[0], ['Network' => 'gone']));
eq('reinstall warns about a missing v1 network', $networkOnly, runReinstall($match[0], ['Networking' => ['Mode' => 'gone']]));
eq('reinstall reads the v1 network when Network is empty', $networkOnly, runReinstall($match[0], ['Network' => '', 'Networking' => ['Mode' => 'gone']]));
eq('reinstall warns with Adjust Ports off', $networkOnly, runReinstall($match[0], ['Network' => 'gone'], $conflict, 'no'));
eq('reinstall warns about a network in the extra parameters', $extraNotice, runReinstall($match[0], ['Network' => 'proxynet', 'ExtraParams' => '--network=gone']));
eq('reinstall does not offer to create the ignored network', null, $GLOBALS['offered']);
eq('reinstall is quiet about the ignored network', null, runReinstall($match[0], ['Network' => 'proxynet', 'ExtraParams' => '--network=mynet']));
eq('reinstall offers nothing when the network in the extra parameters works', null, $GLOBALS['offered']);
eq('reinstall names a missing container', 'This app uses the network of container <strong>gone</strong>, which is not installed. To share its network, install that container first. Otherwise, choose another network before you click Apply.', runReinstall($match[0], ['Network' => 'container:gone'])['text'] ?? null);
eq('reinstall does not contradict the offer to create the network', 'Network <strong>proxynet</strong> is not available on this server. Create it, or choose another network before you click Apply.', runReinstall($match[0], ['Network' => 'proxynet'])['text'] ?? null);
eq('reinstall shows both problems', ['title' => 'Network and port conflicts found', 'text' => "$networkText<br><br>$portText"], runReinstall($match[0], ['Network' => 'gone'], $conflict));
eq('reinstall shows port conflicts alone', ['title' => 'Port conflicts found', 'text' => $portText], runReinstall($match[0], ['Network' => 'mynet'], $conflict));
foreach ([['Network' => 'mynet'], ['Network' => 'container:gluetun'], ['Network' => 'bridge'], ['Network' => []], []] as $stored)
	eq('reinstall is quiet for '.json_encode($stored), null, runReinstall($match[0], $stored));

suite_done();
