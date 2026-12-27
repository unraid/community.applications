<?php
/* The AddContainer popup may offer to create a missing custom Docker network. */
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/load_functions.php';

class DockerUtil {
	public static $drivers = [];
	public static function driver() { return self::$drivers; }
	public static function custom() { return array_keys(array_diff_key(self::$drivers, array_flip(['bridge', 'host', 'none', 'overlaynet']))); }
}
$drivers = ['bridge' => 'bridge', 'host' => 'host', 'none' => 'null', 'br0' => 'macvlan', 'mynet' => 'bridge', 'overlaynet' => 'overlay'];
DockerUtil::$drivers = $drivers;
caTestLoadFunctions('include/helpers.php', ['caCanCreateNetwork']);

foreach (['proxynet', 'immich_internal', 'seafile-net', 'a.b', 'net0', '1net'] as $name)
	eq("'$name' can be created", true, caCanCreateNetwork($name));
$refused = [
	'container:gluetun', 'custom:appflowy', 'bridge', 'host', 'none', 'default', 'container', '', 'MyNet', 'Bridge',
	'br0', 'br1', 'br0.20', 'eth0', 'bond0', 'wlan0', 'wg0', 'mynet', 'overlaynet',
	'-d', '--driver=host', '.net', 'a b', 'a;id', '$(id)', "net\n", '../net', null, ['net'],
];
foreach ($refused as $name)
	eq(json_encode($name).' is not offered', false, caCanCreateNetwork($name));
DockerUtil::$drivers = [];
eq('nothing is offered when Docker does not answer', false, caCanCreateNetwork('proxynet'));
DockerUtil::$drivers = $drivers;

function getPost($name, $default) { return $_POST[$name] ?? $default; }
$source = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/exec.php');

/* The offer added to the popup message. */
preg_match('/^\tif \( isset\(\$missingNetwork\).*?^\t\}/ms', $source, $offer);
ok('the offer exists', isset($offer[0]));
function runOffer($offer, $missingNetwork) {
	$portAdjustMessage = ['title' => 'title', 'text' => 'text'];
	$xmlFile = '/tmp/app.xml';
	$type = 'second';
	eval($offer);
	return $portAdjustMessage;
}
$message = runOffer($offer[0], 'proxynet');
eq('the popup asks about the network', 'text<br><br>Create network <strong>proxynet</strong> and use it for this app?', $message['text']);
eq('the popup can build the same template again', ['proxynet', '/tmp/app.xml', 'second'], [$message['createNetwork']['network'], $message['createNetwork']['xml'], $message['createNetwork']['type']]);
foreach (['container:gluetun', 'eth0', null] as $name)
	eq('no offer for '.json_encode($name), ['title' => 'title', 'text' => 'text'], runOffer($offer[0], $name));
eq('a new install and a reinstall both report the missing network', 2, preg_match_all('/^\t+\$missingNetwork = \$(template\[\'Network\'\]|storedNetwork);/m', $source));

/* Building the template again after creating the network must not count the install again. */
preg_match('/^\t\tif \( ! getPost\("counted",""\) \)\n.*?;$/ms', $source, $count);
ok('the install count exists', isset($count[0]));
const CA_PATHS = ['RepositoryAssets' => 'count/'];
function download_url($url) { $GLOBALS['counted'][] = $url; }
$template = ['Repository' => 'me/app:latest'];
foreach (['' => ['count/me___app'], '1' => []] as $flag => $expected) {
	$GLOBALS['counted'] = [];
	$_POST = ['counted' => (string) $flag];
	eval($count[0]);
	eq("counted='$flag'", $expected, $GLOBALS['counted']);
}

/* The action. Docker is replaced by a script that records its arguments. */
$dir = sys_get_temp_dir().'/ca-create-network-'.getmypid();
mkdir($dir);
file_put_contents("$dir/docker", "#!/bin/sh\nprintf '%s\\n' \"\$@\" > '$dir/args'\nif [ -f '$dir/fail' ]; then echo 'no <free> subnet' >&2; exit 1; fi\necho id\n");
chmod("$dir/docker", 0755);
putenv("PATH=$dir:".getenv('PATH'));
function postReturn($result) { $GLOBALS['result'] = $result; }
caTestLoadFunctions('include/exec.php', ['createDockerNetwork']);
function runCreate($dir, $network) {
	@unlink("$dir/args");
	$_POST['network'] = $network;
	createDockerNetwork();
	return [$GLOBALS['result'], is_file("$dir/args") ? file("$dir/args", FILE_IGNORE_NEW_LINES) : null];
}
eq('the network is created', [['status' => 'ok'], ['network', 'create', 'proxynet']], runCreate($dir, 'proxynet'));
eq('an existing network is fine', [['status' => 'ok'], null], runCreate($dir, 'mynet'));
foreach (['eth0', '--driver=host', 'a;id', 'container:gluetun'] as $name)
	eq("'$name' never reaches Docker", [['error' => 'The network could not be created.'], null], runCreate($dir, $name));
touch("$dir/fail");
eq('a Docker error is shown escaped', ['error' => 'no &lt;free&gt; subnet'], runCreate($dir, 'proxynet')[0]);
array_map('unlink', glob("$dir/*"));
rmdir($dir);

suite_done();
