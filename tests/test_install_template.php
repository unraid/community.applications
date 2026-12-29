<?php
/* createXML writes the template that the AddContainer form opens. It moves paths on a disk or pool that
   this server does not have, uses the appdata folder of the Docker settings, and cleans the texts. */
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/load_functions.php';
require_once dirname(__DIR__) . '/source/community.applications/usr/local/emhttp/plugins/community.applications/include/xml_libs.php';

$dir = sys_get_temp_dir().'/catemplate'.bin2hex(random_bytes(4));
if (! mkdir($dir) || ! mkdir("$dir/templates-user")) exit(1);
register_shutdown_function(function () use ($dir) {
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($files as $file) $file->isDir() ? rmdir($file) : unlink($file);
	rmdir($dir);
});
define('CA_PATHS', [
	'community-templates-info-full' => "$dir/docker.cfg", 'dockerSettings' => "$dir/docker.cfg", 'disksINI' => "$dir/disks.ini", 'mounts' => "$dir/mounts",
	'unRaidVars' => "$dir/var.ini", 'defaultAppdataPath' => '/mnt/user/appdata/', 'dockerManTemplates' => "$dir/templates-user",
	'dockerSearchActive' => "$dir/none", 'RepositoryAssets' => 'https://x/',
]);

/* The parts of the server that this test does not need. */
function getFullGlobals() {}
function getPost($name, $default) { return $_POST[$name] ?? $default; }
function postReturn($answer) { $GLOBALS['answer'] = $answer; }
function download_url($url) {}
function caIsTemplateWritePath($path) { return true; }
function ca_file_put_contents($file, $content) { return file_put_contents($file, $content); }
function getAllInfo() { return []; }
function isTailScaleInstalled() { return $GLOBALS['tailscale']; }
function caDropInfoCache() {}
function debug($message) {}
caTestLoadFunctions('include/helpers.php', ['startsWith', 'searchArray', 'fixAttributes', 'fixHostPath', 'fixPathCase', 'makeXML', 'caExtraParameter', 'caExtraNetworkNote']);
caTestLoadFunctions('include/exec.php', ['createXML']);
$caSettings = ['unRaidVersion' => '7.1.0', 'adjustPorts' => 'no'];
$tailscale = false;

/* A disk is true when it is mounted, false when it is missing, and null when disks.ini has it but it is no folder in /mnt. */
function server(array $disks, string $docker = 'DOCKER_APP_CONFIG_PATH="/mnt/user/appdata/"', string $shares = 'e', string $mounts = ''): void {
	global $dir;
	$ini = '';
	foreach ($disks as $name => $present) {
		$type = preg_match('/^(parity|flash|disk(?=\d))\d*$/', $name, $found) ? ['parity' => 'Parity', 'flash' => 'Boot'][$found[1]] ?? 'Data' : 'Cache';
		$ini .= "[\"$name\"]\nname=\"$name\"\ntype=\"$type\"\nstatus=\"".($present === false ? 'DISK_NP' : 'DISK_OK')."\"\n";
		if ($present && in_array($type, ['Cache', 'Data'])) $mounts .= "/dev/$name /mnt/$name xfs rw 0 0\n";
	}
	file_put_contents("$dir/disks.ini", $ini);
	file_put_contents("$dir/mounts", $mounts);
	file_put_contents("$dir/docker.cfg", "$docker\n");
	file_put_contents("$dir/var.ini", "shareUser=\"$shares\"\n");
}
function create(array $app): SimpleXMLElement {
	global $dir;
	$GLOBALS['templates'] = [$app + ['Name' => 'app', 'Repository' => 'me/app', 'Overview' => 'text', 'Path' => "$dir/app.xml"]];
	$_POST = ['xml' => "$dir/app.xml", 'type' => 'default'];
	createXML();
	return simplexml_load_file("$dir/app.xml");
}
function setting(string $target, string $value, ?string $default = null): array {
	return ['@attributes' => ['Name' => $target, 'Type' => 'Path', 'Target' => $target, 'Default' => $default ?? $value], 'value' => $value];
}
function values(SimpleXMLElement $xml): array { return array_map('strval', iterator_to_array($xml->Config, false)); }

/* Paths on disks and pools */
$app = ['Config' => [
	setting('/config', '/mnt/user/appdata/app'),
	setting('/movies', '/mnt/disk2/movies'),
	setting('/tv', '/mnt/disk1/tv'),
	setting('/remote', '/mnt/remotes/nas/share'),
	setting('/logs', '/var/log/app'),
	['@attributes' => ['Name' => 'text', 'Type' => 'Variable', 'Target' => 'TEXT', 'Default' => ''], 'value' => '/mnt/disk2/x'],
]];
server(['parity' => true, 'disk1' => true, 'disk2' => false, 'cache' => true]);
$xml = create($app);
eq('only the path on a missing disk moves, to the cache pool', ['/mnt/user/appdata/app', '/mnt/cache/movies', '/mnt/disk1/tv', '/mnt/remotes/nas/share', '/var/log/app', '/mnt/disk2/x'], values($xml));
eq('the default moves as well', '/mnt/cache/movies', (string) $xml->Config[1]['Default']);
$cache = ['Config' => [setting('/config', '/mnt/cache/appdata/app')]];
eq('a path on the cache pool stays when there is one', ['/mnt/cache/appdata/app'], values(create($cache)));
server(['disk1' => true, 'cache' => false, 'nvme' => true]);
eq('without a cache pool it moves to another pool', ['/mnt/nvme/appdata/app'], values(create($cache)));
server(['disk1' => true]);
eq('without any pool it moves to a disk', ['/mnt/disk1/appdata/app'], values(create($cache)));
server(['disk1' => true], shares: '-');
eq('a user share moves to a disk when user shares are off', '/mnt/disk1/appdata/app', values(create($app))[0]);

/* A path that is only the disk or pool, names that look like another disk, and both versions of a template */
server(['disk1' => true, '-cache' => false, 'paritypool' => true, 'mydisks' => true, 'flash' => true]);
function path(string $value): string { return values(create(['Config' => [setting('/x', $value)]]))[0]; }
function volumePath(string $value): string { return (string) create(['Data' => ['Volume' => [['HostDir' => $value, 'ContainerDir' => '/x']]]])->Data->Volume->HostDir; }
foreach ([
	'/mnt/cache'        => '/mnt/paritypool',
	'/mnt/cache/'       => '/mnt/paritypool/',
	'/mnt/cache/a/b'    => '/mnt/paritypool/a/b',
	'//mnt/cache/a'     => '/mnt/paritypool/a',
	'/x/mnt/cache/a'    => '/x/mnt/cache/a',
	'/mnt/paritypool/a' => '/mnt/paritypool/a',
	'/mnt/mydisks/a'    => '/mnt/mydisks/a',
	'/mnt/disk1/a'      => '/mnt/disk1/a',
	'/mnt/disks/a'      => '/mnt/disks/a',
	'/mnt/remotes/a'    => '/mnt/remotes/a',
	'/mnt/addons/a'     => '/mnt/addons/a',
	'/mnt/rootshare/a'  => '/mnt/rootshare/a',
	'/mnt/user '        => '/mnt/user',
	'/mnt'              => '/mnt',
] as $asked => $expected) eq("$asked, in both versions of a template", [$expected, $expected], [path($asked), volumePath($asked)]);
eq('user0 moves when it is not mounted', '/mnt/paritypool/a', path('/mnt/user0/a'));
server(['cache' => true], mounts: "shfs /mnt/user0 fuse.shfs rw 0 0\n/dev/sdb1 /mnt/custom xfs rw 0 0\n");
eq('what is mounted stays', ['/mnt/user0/a', '/mnt/custom/a'], [path('/mnt/user0/a'), path('/mnt/custom/a')]);
server(['parity' => true, 'flash' => true]);
eq('without any disk or pool nothing changes', '/mnt/cache/a', path('/mnt/cache/a'));

/* disks.ini also has the other devices of a pool, empty slots, and the boot pool. Those are no folders in /mnt. */
server(['parity' => true, 'disk1' => true, 'flash' => true, 'flash2' => null]);
eq('the second device of the boot pool is not used', '/mnt/disk1/a', path('/mnt/cache/a'));
server(['disk1' => true, 'fast' => false, 'fast2' => null], mounts: "/dev/x /mnt/fast btrfs rw 0 0\n");
eq('a pool with an empty first slot', ['/mnt/fast/a', '/mnt/fast/a'], [path('/mnt/cache/a'), volumePath('/mnt/cache/a')]);
server(['disk1' => true, 'cache' => true, 'cache2' => null]);
eq('the second device of a pool is not a folder', '/mnt/cache/a', path('/mnt/cache2/a'));
server(['cache' => null, 'disk1' => true]);
eq('a pool that is not mounted is not used', '/mnt/disk1/a', path('/mnt/cache/a'));
server(['cache' => null, 'disk1' => true], mounts: "overlay /mnt/cache/system/docker/merged overlay rw 0 0\n");
eq('also not when something in it is mounted', '/mnt/disk1/a', path('/mnt/other/a'));
file_put_contents("$dir/mounts", "//nas/share /mnt/deep/my\\040share cifs rw 0 0\n", FILE_APPEND);
foreach ([
	'/mnt/cache/a'                      => '/mnt/disk1/a',
	'/mnt/Cache/a'                      => '/mnt/disk1/a',
	'/mnt/cache/system/docker/mergedx'  => '/mnt/disk1/system/docker/mergedx',
	'/mnt/cache/system/docker/merged'   => '/mnt/cache/system/docker/merged',
	'/mnt/Cache/system/docker/merged/a' => '/mnt/cache/system/docker/merged/a',
	'/mnt/deep/my share/a'              => '/mnt/deep/my share/a',
	'/mnt/deep//my share//a'            => '/mnt/deep/my share/a',
	'/mnt/deep/a'                       => '/mnt/disk1/a',
] as $asked => $expected) eq("$asked, next to a mount in a folder that is not mounted", [$expected, $expected], [path($asked), volumePath($asked)]);
server(['disk1' => true, 'tank' => true]);
file_put_contents("$dir/mounts", "tank/appdata /mnt/tank/appdata zfs rw 0 0\n", FILE_APPEND);
eq('a pool with datasets is used', '/mnt/tank/a', path('/mnt/other/a'));
server(['a' => true, 'cache' => true, 'disk3' => false], mounts: "/dev/md3p1 /mnt/disk3 xfs rw 0 0\n");
eq('the pool named cache comes first', '/mnt/cache/a', path('/mnt/other/a'));
eq('a missing disk that the parity emulates stays', '/mnt/disk3/a', path('/mnt/disk3/a'));
foreach (['/mnt/User/Media' => '/mnt/user/Media', '/mnt/Disk3/tv' => '/mnt/disk3/tv', '/mnt/Disks/usb' => '/mnt/disks/usb', '/mnt/CACHE' => '/mnt/cache'] as $asked => $expected)
	eq("$asked only differs in capitals", [$expected, $expected], [path($asked), volumePath($asked)]);

/* The appdata folder of the Docker settings */
$single = ['Config' => setting('/config', '/mnt/user/appdata/app')];
foreach ([
	'DOCKER_APP_CONFIG_PATH="/mnt/cache/docker/"' => '/mnt/cache/docker/app',
	'DOCKER_APP_CONFIG_PATH="/mnt/cache/docker"'  => '/mnt/cache/docker/app',
	'DOCKER_APP_CONFIG_PATH=""'                   => '/mnt/user/appdata/app',
	'DOCKER_ENABLED="yes"'                        => '/mnt/user/appdata/app',
] as $docker => $expected) {
	server(['cache' => true], $docker);
	$xml = create($single);
	eq("docker.cfg has $docker", [$expected, $expected, $expected], [values($xml)[0], (string) $xml->Config['Default'], volumePath('/mnt/user/appdata/app')]);
}
server(['cache' => true], 'DOCKER_APP_CONFIG_PATH="/mnt/cache/docker/"');
foreach (['/mnt//user/appdata/app', '//mnt/user//appdata/app', '/mnt/user/appdata//app'] as $asked)
	eq("$asked is in the appdata folder", ['/mnt/cache/docker/app', '/mnt/cache/docker/app'], [path($asked), volumePath($asked)]);
eq('only that folder, with or without a slash', ['/mnt/cache/docker', '/mnt/user/appdata2/x'], [path('/mnt/user/appdata'), path('/mnt/user/appdata2/x')]);

/* A folder that exists with other capitals is used, because Linux would make a second one */
server(['cache' => true]);
mkdir("$dir/Media/TV", 0777, true);
$xml = create(['Config' => [setting('/tv', "$dir/media/tv/new"), setting('/media', '', "$dir/MEDIA")]]);
eq('a folder with other capitals', ["$dir/Media/TV/new", "$dir/Media"], [values($xml)[0], (string) $xml->Config[1]['Default']]);
eq('also in a version 1 template', "$dir/Media/TV/new", volumePath("$dir/media/tv/new"));
eq('the default keeps its capitals when there is a value', "$dir/MEDIA", (string) create(['Config' => [setting('/media', '/x', "$dir/MEDIA")]])->Config['Default']);
mkdir("$dir/season/1", 0777, true);
eq('a folder that is only the same as a number is another folder', "$dir/season/01/new", path("$dir/season/01/new"));
eq('the name of a Docker volume is not a folder', ['TMP', 'TMP', 'Tmp/x'], [path('TMP'), volumePath('TMP'), path('Tmp/x')]);
/* Only a disk where capitals matter can have these three */
foreach (['MEDIA', 'Media', 'media'] as $name) @mkdir("$dir/three/$name", 0777, true);
if (count(scandir("$dir/three")) === 5)
	foreach (['MEDIA', 'Media', 'media'] as $name) eq("three folders with different capitals: $name", "$dir/three/$name/x", path("$dir/three/$name/x"));

/* Tailscale: the fallback folder is added next to a single setting */
$tailscale = true;
eq('the Tailscale folder is added after a single setting', ['/mnt/user/appdata/app', '/data2'], values(create(['Config' => setting('/data2', '/mnt/user/appdata/app')])));
$tailscale = false;

/* Requires: the marks around a name that CA can search for */
foreach ([
	'Requires a //Postgres\\\\ database and //Nginx Proxy Manager\\\\.' => 'Requires a Postgres database and Nginx Proxy Manager.',
	'See https://x.com/a and //Redis\\\\'                               => 'See https://x.com/a and Redis',
	'Requires //Redis&#92;&#92; first'                                  => 'Requires Redis first',
	'//URL:https://h.io/my_app.xml\\\\ first'                           => 'URL:https://h.io/my_app.xml first',
	'//**Redis**\\\\ first'                                             => 'Redis first',
	'See https://x.com/a\\\\b'                                          => 'See https://x.com/a\\\\b',
	'See https://x.com // C:\\dir'                                      => 'See https://x.com // C:\\dir',
] as $requires => $expected)
	eq("Requires: $requires", $expected, (string) create(['Requires' => $requires])->Requires);

suite_done();
