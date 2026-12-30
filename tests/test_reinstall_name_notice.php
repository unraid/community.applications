<?php
/* An app in Previous Apps can have the name of a container that was added outside of CA. Unraid removes
   that container on Apply, so the Add Container page has to say so. The saved template stays as it is.
   Docker allows plex and PLEX together, but both have the same template file on the flash drive. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';

$dir = sys_get_temp_dir().'/careinstall'.bin2hex(random_bytes(4));
if (! mkdir($dir)) exit(1);
register_shutdown_function(function () use ($dir) {
	array_map('unlink', glob("$dir/*"));
	rmdir($dir);
});
file_put_contents("$dir/docker.cfg", '');
define('CA_PATHS', ['community-templates-info-full'=>"$dir/docker.cfg", 'dockerSettings'=>"$dir/docker.cfg", 'dockerSearchActive'=>"$dir/none", 'dockerManTemplates'=>$dir]);
$templates = [['Name'=>'other']];

class DockerUtil {
	public static function custom() { return ['br0']; }
}
function getFullGlobals() {}
function getPost($name, $default) { return $_POST[$name] ?? $default; }
function postReturn($answer) { $GLOBALS['answer'] = $answer; }
function readXmlFile($file) { return $GLOBALS['stored']; }
function ca_file_put_contents($file, $content) { $GLOBALS['written'] = $file; }
/* The stored list is out of date: only a new question to Docker finds the containers. */
function getAllInfo($force = false) { return $force ? array_map(function ($name) { return ['Name'=>$name]; }, $GLOBALS['containers']) : []; }
function getPortsInUse() { return []; }
function getStoppedBridgePorts($info) { return array_column($info, 'Name'); }
function findTemplatePortConflicts($template, $ports) { $GLOBALS['checked'] = $ports; return $GLOBALS['conflicts']; }
function caCanCreateNetwork($network) { return $network === 'proxynet'; }
function caDropInfoCache() {}
caTestLoadFunctions('include/helpers.php', ['startsWith', 'caMissingNetworkNote', 'caTemplateNetwork', 'caExtraParameter', 'caInstallNetwork', 'caExtraNetworkNote', 'caNetworkContainersFirst', 'caTemplateNetworkContainer']);
caTestLoadFunctions('include/exec.php', ['createXML', 'checkMultiPortConflicts']);

/* What the Add Container page shows for a saved template, or null when it shows nothing. */
function notice($stored, array $containers, string $type = 'user', array $conflicts = [], string $adjustPorts = 'yes'): ?array {
	$GLOBALS['stored'] = is_array($stored) ? $stored + ['Network'=>'bridge'] : $stored;
	$GLOBALS['containers'] = $containers;
	$GLOBALS['conflicts'] = $conflicts;
	$GLOBALS['caSettings'] = ['adjustPorts'=>$adjustPorts];
	$GLOBALS['answer'] = $GLOBALS['written'] = null;
	$_POST = ['xml'=>'/boot/config/plugins/dockerMan/templates-user/my-plex.xml', 'type'=>$type, 'counted'=>1];
	createXML();
	eq('the form opens', 'ok', $GLOBALS['answer']['status'] ?? null);
	eq('the saved template is not written', null, $GLOBALS['written']);
	return json_decode($GLOBALS['answer']['portAdjustMessage'], true);
}

$text = 'A container named <strong>plex</strong> already exists, and Apply replaces it. To keep it, enter a name that no other container has before you click Apply.';
$name = ['type'=>'warning', 'title'=>'Name already in use', 'text'=>$text];
$port = [['port'=>8080, 'label'=>'']];
eq('a container has the name', $name, notice(['Name'=>'plex'], ['other', 'plex']));
eq('it is reported with Adjust Ports off', $name, notice(['Name'=>'plex'], ['plex'], 'user', $port, 'no'));
eq('no container has the name', null, notice(['Name'=>'plex'], ['other']));
eq('there are no containers', null, notice(['Name'=>'plex'], []));
$case = ['type'=>'warning', 'title'=>'Name already in use', 'text'=>'A container named <strong>PLEX</strong> already exists. Unraid uses one template file for both names, so the settings of one container could be lost. Enter a name that no other container has before you click Apply.'];
eq('a container has the name in other case', $case, notice(['Name'=>'plex'], ['other', 'PLEX']));
eq('the container that is replaced comes first', $name, notice(['Name'=>'plex'], ['PLEX', 'plex']));
eq('a dot in the name is only a dot', null, notice(['Name'=>'my.app'], ['my-app']));
eq('a longer name is another name', null, notice(['Name'=>'plex'], ['plex2', 'myplex']));
eq('Unraid drops the spaces of a saved name', $name, notice(['Name'=>' pl ex'], ['plex']));
eq('an app that is edited has its own name', null, notice(['Name'=>'plex'], ['plex'], 'edit'));
eq('a template without a name', null, notice([], ['plex']));
eq('a template without a name and a container without one', null, notice([], ['']));
eq('a template that cannot be read', null, notice(false, ['plex']));

eq('ports in use are shown below the name', ['type'=>'warning', 'title'=>'Name already in use', 'text'=>"$text<br><br>port <strong>8080</strong><br><br>These ports were not automatically adjusted."], notice(['Name'=>'plex'], ['plex'], 'user', $port));
eq('the ports of stopped containers are checked too', ['plex'], $GLOBALS['checked']);
eq('ports in use alone are unchanged', 'Port conflicts found', notice(['Name'=>'plex'], [], 'user', $port)['title'] ?? null);
$both = notice(['Name'=>'plex', 'Network'=>'proxynet'], ['plex']);
eq('a missing network is shown below the name', 0, strpos($both['text'] ?? '', "$text<br><br>Network <strong>proxynet</strong>"));
eq('the missing network can still be created', 'proxynet', $both['createNetwork']['network'] ?? null);
$extra = notice(['Name'=>'plex', 'ExtraParams'=>'--network=gone'], ['plex']);
eq('a network in the extra parameters is shown below the name', 0, strpos($extra['text'] ?? '', "$text<br><br>Network <strong>gone</strong>"));
ok('the name is escaped', strpos(notice(['Name'=>'<img src=x>'], ['<imgsrc=x>'])['text'] ?? '', '<strong>&lt;imgsrc=x&gt;</strong>') !== false);

/* Reinstall without the form refuses a name that is taken. */
$DockerClient = new class { public function getDockerContainers() { return array_map(function ($name) { return ['Name'=>$name]; }, $GLOBALS['containers']); } };
function taken(array $names, array $containers): array {
	$GLOBALS['stored'] = false;
	$GLOBALS['containers'] = $containers;
	$_POST = ['templates'=>json_encode($names)];
	checkMultiPortConflicts();
	return $GLOBALS['answer']['existing'];
}
$caSettings['adjustPorts'] = 'no';
eq('Reinstall: the name is taken', ['plex'], taken(['plex'], ['other', 'plex']));
eq('Reinstall: the name is taken, with a capital', ['Plex'], taken(['Plex'], ['Plex']));
eq('Reinstall: the container in other case is named', ['PLEX'], taken(['plex'], ['PLEX']));
eq('Reinstall: the saved name is in other case', ['plex'], taken(['PLEX'], ['plex']));
eq('Reinstall: the name is free', [], taken(['plex'], ['plex2']));
eq('Reinstall: only the taken names are listed', ['B'], taken(['a', 'b', 'c'], ['other', 'B']));
suite_done();
