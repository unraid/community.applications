<?php
/* An install must keep a template's network when a custom Docker network has that name. */
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/load_functions.php';

class DockerUtil {
	public static $networks = [];
	public static function custom() { return self::$networks; }
	public static function driver() { return ['bridge' => 'bridge', 'br0' => 'macvlan', 'ca_test_network' => 'bridge', 'host' => 'host', 'none' => 'null']; }
}
class TestDockerClient {
	public function getDockerContainers() { return [['Name' => 'gluetun']]; }
}
$DockerClient = new TestDockerClient();
caTestLoadFunctions('include/helpers.php', ['caMissingNetworkNote', 'caTemplateNetwork']);

$source = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/exec.php');
preg_match('/^\t\tif \( isset\(\$template\[\'Networking\'\]\[\'Mode\'\]\).*?^\t\t\}/ms', $source, $block);
ok('network block exists', isset($block[0]));

function resolveNetwork(array $template, array $networks): array {
	DockerUtil::$networks = $networks;
	eval($GLOBALS['block'][0]);
	return $template;
}

$name = 'ca_test_network';

eq('existing custom network is kept', $name, resolveNetwork(['Network' => $name], ['br0', $name])['Network']);
eq('upper case in a network name is kept', 'CA_Test_Network', resolveNetwork(['Network' => 'CA_Test_Network'], ['CA_Test_Network'])['Network']);
$old = resolveNetwork(['Networking' => ['Mode' => $name]], [$name]);
eq('existing custom network from the old format is kept', $name, $old['Network']);
eq('old format mode is kept', $name, $old['Networking']['Mode'] ?? null);

$missing = resolveNetwork(['Network' => $name, 'Networking' => ['Mode' => $name]], ['br0', 'other']);
eq('missing network falls back', 'br0', $missing['Network']);
ok('missing network clears the old format mode', !isset($missing['Networking']['Mode']));
eq('Docker names are case sensitive', 'br0', resolveNetwork(['Network' => 'CA_Test_Network'], ['br0', $name])['Network']);
foreach (['bond0', 'eth0', 'wlan0'] as $main)
	eq("a server without br0 falls back to $main", $main, resolveNetwork(['Network' => $name], ['other', $main])['Network']);
eq('br0 is preferred', 'br0', resolveNetwork(['Network' => $name], ['wlan0', 'eth0', 'br0'])['Network']);
eq('no main Docker network falls back to none', 'none', resolveNetwork(['Network' => $name], ['other'])['Network']);
eq('the network of an installed container is kept', 'container:gluetun', resolveNetwork(['Network' => 'container:gluetun'], ['br0'])['Network']);
eq('an upper case prefix is corrected', 'container:gluetun', resolveNetwork(['Network' => 'Container:gluetun'], ['br0'])['Network']);
foreach (['missing', 'Gluetun', 'glue', ''] as $container)
	eq("the network of container '$container' falls back", 'br0', resolveNetwork(['Network' => "container:$container"], ['br0'])['Network']);
eq('bridge is untouched', 'bridge', resolveNetwork(['Network' => 'bridge'], [])['Network']);
eq('host is untouched', 'host', resolveNetwork(['Network' => 'host'], [])['Network']);
eq('none is untouched', 'none', resolveNetwork(['Network' => 'none'], [])['Network']);
if (file_exists('/sys/class/net/lo'))
	eq('an interface that is not a Docker network falls back', 'br0', resolveNetwork(['Network' => 'lo'], ['br0'])['Network']);

foreach ([['Network' => ['@attributes' => ['x' => '1'], 'value' => $name]], ['Network' => [], 'Networking' => ['Mode' => ['@attributes' => ['x' => '1'], 'value' => $name]]]] as $tagged)
	eq('a network tag with an attribute is kept: '.json_encode($tagged), $name, resolveNetwork($tagged, [$name])['Network']);

/* Custom bridges publish host ports, so the port conflict checks must cover them. */
caTestLoadFunctions('include/helpers.php', array_merge(
	['caPortProto', 'caBuildTakenPorts', 'adjustTemplatePorts', 'findTemplatePortConflicts', 'caExtraParameter', 'caInstallNetwork', 'getTemplateBridgePorts', 'getStoppedBridgePorts'],
	strpos(file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/helpers.php'), 'function caNetworkPublishesPorts(') ? ['caNetworkPublishesPorts'] : []
));
foreach (['bridge' => true, $name => true, 'br0' => false, 'host' => false, 'none' => false, 'missing' => false, '' => false] as $network => $publishes) {
	$port = ['@attributes' => ['Type' => 'Port', 'Default' => '8080', 'Mode' => 'tcp', 'Description' => 'Web', 'Name' => 'Web', 'Target' => '80'], 'value' => '8080'];
	$template = ['Network' => $network, 'Config' => [$port]];
	$label = $network === '' ? 'no network' : $network;
	eq("$label: conflict is found", $publishes ? 1 : 0, count(findTemplatePortConflicts($template, ['8080/tcp'])));
	eq("$label: batch reserves the port", $publishes ? ['8080/tcp'] : [], getTemplateBridgePorts($template));
	$stopped = [['Running' => false, 'NetworkMode' => $network, 'Ports' => [['PublicPort' => 8080, 'Type' => 'tcp']]]];
	eq("$label: stopped container reserves the port", $publishes ? ['8080/tcp'] : [], getStoppedBridgePorts($stopped));
	adjustTemplatePorts($template, ['8080/tcp']);
	eq("$label: port in use is moved", $publishes ? '8081' : '8080', $template['Config'][0]['value']);

	/* The old format keeps the network in Networking/Mode. */
	$old = ['Network' => '', 'Networking' => ['Mode' => $network], 'Config' => [$port]];
	eq("$label, old format: conflict is found", $publishes ? 1 : 0, count(findTemplatePortConflicts($old, ['8080/tcp'])));
	eq("$label, old format: batch reserves the port", $publishes ? ['8080/tcp'] : [], getTemplateBridgePorts($old));
	adjustTemplatePorts($old, ['8080/tcp']);
	eq("$label, old format: port in use is moved", $publishes ? '8081' : '8080', $old['Config'][0]['value']);
}

/* A template with one setting has no list around it. Moving its port must keep it valid. */
if (!function_exists('debug')) {
	function debug($message) {}
}
caTestLoadFunctions('include/helpers.php', ['makeXML', 'fixAttributes']);
require_once dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/xml_libs.php';
foreach (['8080/tcp' => '8081', '9000/tcp' => '8080'] as $used => $expected) {
	$single = ['Name' => 'app', 'Overview' => '', 'Network' => $name, 'Config' => $port];
	adjustTemplatePorts($single, [$used]);
	$xml = makeXML($single);
	$config = $xml ? simplexml_load_string($xml)->Config : [];
	eq("one setting with $used in use: the XML is valid", [1, 'Port', '80', $expected], $xml ? [count($config), (string) $config['Type'], (string) $config['Target'], (string) $config] : false);
}

suite_done();
