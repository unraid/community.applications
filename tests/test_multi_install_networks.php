<?php
/* A Previous Apps batch reports missing Docker networks before anything is installed. */
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/load_functions.php';

class DockerUtil {
	public static $drivers = ['bridge' => 'bridge', 'host' => 'host', 'none' => 'null', 'br0' => 'macvlan', 'mynet' => 'bridge'];
	public static function driver() { return self::$drivers; }
	public static function custom() { return array_keys(array_diff_key(self::$drivers, array_flip(['bridge', 'host', 'none']))); }
}
$DockerClient = new class {
	public function getDockerContainers() { return [['Name' => 'vpn']]; }
};
$dir = sys_get_temp_dir().'/ca-multi-networks-'.getmypid();
mkdir($dir);
define('CA_PATHS', ['community-templates-info-full' => __FILE__, 'dockerManTemplates' => $dir]);
$caSettings = ['adjustPorts' => 'yes'];
$portsInUse = ['8080/tcp'];
function tr($text) { return $text; }
function getPost($name, $default) { return $_POST[$name] ?? $default; }
function postReturn($result) { $GLOBALS['result'] = $result; }
function getAllInfo() { return []; }
function getStoppedBridgePorts($all) { return []; }
function getPortsInUse() { return $GLOBALS['portsInUse']; }
function readXmlFile($path, $generic, $stats) { return is_file($path) ? json_decode(file_get_contents($path), true) : false; }
caTestLoadFunctions('include/helpers.php', ['startsWith', 'caPortProto', 'caBuildTakenPorts', 'caTemplateNetwork', 'caMissingNetworkNote', 'caExtraParameter', 'caInstallNetwork', 'caTemplateNetworkContainer', 'caNetworkContainersFirst', 'caCanCreateNetwork', 'caMissingTemplateNetworks', 'getTemplateBridgePorts']);
caTestLoadFunctions('include/exec.php', ['checkMultiPortConflicts']);

/* The driver list is cached per request in production, so read it directly here. */
function caNetworkPublishesPorts($network) { return (DockerUtil::$drivers[$network] ?? '') === 'bridge'; }

function check($dir, array $apps) {
	array_map('unlink', glob("$dir/*"));
	foreach ($apps as $name => $template) {
		if (isset($template['port'])) $template['Config'] = [['@attributes' => ['Type' => 'Port', 'Mode' => 'tcp'], 'value' => $template['port']]];
		file_put_contents("$dir/my-$name.xml", json_encode($template));
	}
	$_POST['templates'] = json_encode(array_keys($apps));
	checkMultiPortConflicts();
	return $GLOBALS['result'];
}
function missing($network, $create, ...$apps) { return ['network' => $network, 'create' => $create, 'apps' => $apps]; }

foreach (['bridge', 'host', 'none', 'br0', 'mynet', 'container:vpn', ''] as $network)
	eq("'$network' is available", [], check($dir, ['app' => ['Network' => $network]])['networks']);

eq('apps on the same missing network are listed together', [missing('proxynet', true, 'one', 'two')],
	check($dir, ['one' => ['Network' => 'proxynet'], 'ok' => ['Network' => 'bridge'], 'two' => ['Network' => 'proxynet']])['networks']);
eq('an old format template', [missing('proxynet', true, 'app')], check($dir, ['app' => ['Networking' => ['Mode' => 'proxynet']]])['networks']);
eq('a server interface cannot be created', [missing('br5', false, 'app')], check($dir, ['app' => ['Network' => 'br5']])['networks']);
eq('additional networks', [missing('backend', true, 'app'), missing('front', true, 'app')],
	check($dir, ['app' => ['Network' => 'mynet', 'ExtraNetworks' => 'br0, backend,front backend']])['networks']);
eq('an empty additional networks tag', [], check($dir, ['app' => ['Network' => 'bridge', 'ExtraNetworks' => []]])['networks']);

$child = ['Network' => 'container:parent'];
eq('a container installed earlier in the batch shares its network', [], check($dir, ['parent' => ['Network' => 'bridge'], 'child' => $child])['networks']);
$bridge = ['Network' => 'bridge'];
foreach ([
	['none', '--network=proxynet', [missing('proxynet', true, 'app')]],
	['bridge', '--restart=always --net proxynet', [missing('proxynet', true, 'app')]],
	['bridge', "--network='proxynet'", [missing('proxynet', true, 'app')]],
	['bridge', '--network=name=proxynet,alias=x', [missing('proxynet', true, 'app')]],
	['bridge', '--network=name=proxynet,ip=172.30.0.5', [missing('proxynet', false, 'app')]],
	['gone', '--network=mynet', []],
	['gone', '--network=default', []],
	['container:old', '--net=container:vpn', []],
	['mynet', '--label "x --network=gone"', []],
	['mynet', '--network-alias=gone', []],
	['bridge', '--net "container:vpn" --init', []],
	['bridge', "--net 'proxynet' -d", [missing('proxynet', true, 'app')]],
	['bridge', "--net 'proxynet'", [missing('proxynet', true, 'app')]],
	['bridge', "--network='proxynet' -e 'A=b'", [missing('proxynet', true, 'app')]],
	['bridge', '--network="proxynet" --label "y"', [missing('proxynet', true, 'app')]],
	['bridge', "--network='proxynet' --label 'x --net=foo'", [missing('proxynet', true, 'app')]],
	['bridge', '--label "a \" --network=gone"', []],
] as [$network, $params, $expected])
	eq("$network with $params", $expected, check($dir, ['app' => ['Network' => $network, 'ExtraParams' => $params]])['networks']);
eq('a fixed IP needs a subnet CA cannot know', [missing('proxynet', false, 'fixed'), missing('proxynet', true, 'other')],
	check($dir, ['fixed' => ['Network' => 'proxynet', 'MyIP' => '172.30.0.5'], 'other' => ['Network' => 'proxynet']])['networks']);
foreach (['--label "note=--ip=172.30.0.5"' => true, "--label 'a,ip=1'" => true, '-e A=b,ip=1' => true, '--ipc=host' => true, '--ip=172.30.0.5' => false, '--ip6 fd00::5' => false] as $params => $create)
	eq("a missing network with $params", [missing('proxynet', $create, 'app')], check($dir, ['app' => ['Network' => 'proxynet', 'ExtraParams' => $params]])['networks']);
foreach ([['bridge', '', true], ['bridge', '--network=mynet', true], ['bridge', '--network=br0', false], ['bridge', '--net=container:vpn', false], ['br0', '--network=bridge', false], ['none', '--network=mynet', false]] as [$network, $params, $conflict])
	eq("port 8080 on $network with '$params'", $conflict ? [['name' => 'app']] : [], check($dir, ['app' => ['Network' => $network, 'ExtraParams' => $params, 'port' => '8080']])['conflicts']);
$known = check($dir, ['app' => ['Network' => 'bridge', 'ExtraNetworks' => 'proxynet', 'port' => '8080']]);
eq('no network is offered for an app with a known port conflict', [[['name' => 'app']], []], [$known['conflicts'], $known['networks']]);
eq('a fixed IP on an existing network is fine', [], check($dir, ['app' => ['Network' => 'mynet', 'MyIP' => '172.30.0.5']])['networks']);
eq('an additional network CA cannot create does not block the app', [], check($dir, ['app' => ['Network' => 'bridge', 'ExtraNetworks' => 'br5,MyNet']])['networks']);
$late = check($dir, ['other' => $bridge, 'child' => $child, 'parent' => $bridge]);
eq('so does one selected later', [], $late['networks']);
eq('because it is installed first', ['parent', 'other', 'child'], $late['order']);
eq('every shared container goes first, then the rest in order', ['p1', 'p2', 'a', 'c1', 'b', 'c2'],
	check($dir, ['a' => $bridge, 'c1' => ['Network' => 'container:p1'], 'b' => $bridge, 'c2' => ['Network' => 'container:p2'], 'p2' => $bridge, 'p1' => $bridge])['order']);
eq('a shared container that shares a network itself', ['top', 'mid', 'low'],
	check($dir, ['low' => ['Network' => 'container:mid'], 'mid' => ['Network' => 'container:top'], 'top' => $bridge])['order']);
eq('names made of digits stay text', ['2', '1'], check($dir, ['1' => ['Network' => 'container:2'], '2' => $bridge])['order']);
$loop = check($dir, ['x' => ['Network' => 'container:y'], 'y' => ['Network' => 'container:x']]);
eq('containers that share with each other are refused', ['x', 'y'], array_merge(...array_column($loop['networks'], 'apps')));
$extra = ['Network' => 'none', 'ExtraParams' => '--restart=always --net=container:parent'];
eq('a container in the extra parameters', [['parent', 'child'], []], [check($dir, ['child' => $extra, 'parent' => $bridge])['order'], $result['networks']]);
$gone = check($dir, ['child' => $extra, 'sibling' => $child, 'other' => $bridge]);
eq('a container that is nowhere blocks every app that shares it', [missing('container:parent', false, 'child', 'sibling')], $gone['networks']);
eq('an installed container is not reordered', ['other', 'child'], check($dir, ['other' => $bridge, 'child' => ['Network' => 'container:vpn']])['order']);
eq('apps wait with a shared container whose network can be created', [missing('proxynet', true, 'parent', 'child')],
	check($dir, ['child' => $child, 'parent' => ['Network' => 'proxynet']])['networks']);
eq('and are refused when it cannot be', [missing('br5', false, 'parent'), missing('container:parent', false, 'child')],
	check($dir, ['child' => $child, 'parent' => ['Network' => 'br5']])['networks']);
$ports = check($dir, ['parent' => ['Network' => 'bridge', 'port' => '8080'], 'child' => $child]);
eq('an app goes with a container skipped for its ports', [[['name' => 'parent'], ['name' => 'child', 'container' => 'parent']], []], [$ports['conflicts'], $ports['networks']]);

$apps = ['one' => ['Network' => 'proxynet', 'port' => '8080'], 'two' => ['Network' => 'proxynet', 'port' => '9000'], 'three' => ['Network' => 'bridge', 'port' => '9000']];
eq('ports wait for the network', [], check($dir, $apps)['conflicts']);
DockerUtil::$drivers['proxynet'] = 'bridge';
eq('ports are checked once the network exists', [['name' => 'one'], ['name' => 'three']], check($dir, $apps)['conflicts']);
eq('and the network is no longer missing', [], $result['networks']);
unset(DockerUtil::$drivers['proxynet']);

$caSettings['adjustPorts'] = 'no';
$off = check($dir, ['one' => ['Network' => 'proxynet'], 'two' => ['Network' => 'bridge', 'port' => '8080']]);
eq('networks are checked with Adjust Ports off', [missing('proxynet', true, 'one')], $off['networks']);
eq('ports are not', [], $off['conflicts']);
eq('an empty batch', ['conflicts' => [], 'existing' => [], 'networks' => [], 'order' => []], check($dir, []));

array_map('unlink', glob("$dir/*"));
rmdir($dir);
suite_done();
