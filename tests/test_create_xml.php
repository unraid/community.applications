<?php
/* createXML writes the template that dockerMan installs. It adjusts the template to this server:
   paths on disks that are not there, networks that do not exist, and names that are taken. */
require_once __DIR__ . "/sandbox.php";

/** The disks of the server, the ones that are not present with "-" in front. */
function disks(string ...$names): void {
	$ini = $mounts = "";
	foreach ($names as $name) {
		$mark = $name[0];
		$name = ltrim($name,"-+");
		$type = preg_match('/^(parity|flash|disk(?=\d))\d*$/',$name,$found) ? ["parity"=>"Parity","flash"=>"Boot"][$found[1]] ?? "Data" : "Cache";
		$ini .= "[\"$name\"]\nname=\"$name\"\ntype=\"$type\"\nstatus=\"" . ($mark === "-" ? "DISK_NP" : "DISK_OK") . "\"\n";
		if ( $mark !== "-" && $mark !== "+" && in_array($type,["Cache","Data"]) ) $mounts .= "/dev/$name /mnt/$name xfs rw 0 0\n";
	}
	boxFile("/var/local/emhttp/disks.ini",$ini);
	boxFile("/proc/mounts",$mounts);
}
/** Mount something else in /mnt. */
function mounted(string $lines): void { boxFile("/proc/mounts",file_get_contents(box("/proc/mounts")) . $lines); }
/** Create the XML of an app with these values, and return it. */
function create(array $values, string $type = "default"): SimpleXMLElement {
	global $caPaths, $SANDBOX;
	$path = $caPaths['templates-community'] . "/repo/app.xml";
	feed(app(["Name"=>"Other"]),app($values + ["Name"=>"New App","Path"=>$path,"Repository"=>"someone/app:latest"]));
	$GLOBALS['answer'] = request("createXML",["xml"=>$path,"type"=>$type]);
	return simplexml_load_file($path);
}
/** A path of the container. */
function pathSetting(string $target, string $value, string $default = ""): array {
	return ["@attributes"=>["Name"=>$target,"Type"=>"Path","Target"=>$target,"Default"=>$default ?: $value],"value"=>$value];
}
boxFile("/boot/config/docker.cfg","DOCKER_APP_CONFIG_PATH=\"/mnt/user/appdata/\"\n");
boxFile("/var/local/emhttp/var.ini","shareUser=\"e\"\n");
disks("parity","disk1","-disk2","cache","flash");
writeJsonFile($caPaths['info'],[["Name"=>"unrelated"]]);

$xml = create(["OriginalOverview"=>"the full text","Overview"=>"short","Icon"=>"https://x/i.png","Icon-black"=>"https://x/black.png"]);
eq("the request worked","ok",$answer['status']);
eq("spaces in the name become dashes","New-App",(string)$xml->Name);
eq("the full overview is used","the full text",(string)$xml->Overview);
eq("the icon for this theme is used","https://x/black.png",(string)$xml->Icon);
eq("the install is counted",[$caPaths['RepositoryAssets'] . "someone___app"],$downloaded);

// Paths. The first pool is used in place of a disk that is not there.
$config = [
	pathSetting("/config","/mnt/user/appdata/app"),
	pathSetting("/movies","/mnt/disk2/movies"),
	pathSetting("/tv","/mnt/disk1/tv"),
	pathSetting("/fast","/mnt/nvme/fast"),
	pathSetting("/remote","/mnt/remotes/nas/share"),
	pathSetting("/logs","/var/log/app"),
	["@attributes"=>["Name"=>"text","Type"=>"Variable","Target"=>"TEXT","Default"=>"/mnt/disk2/x"],"value"=>"/mnt/disk2/x"],
];
$values = fn($xml) => array_map("strval",iterator_to_array($xml->Config,false));
$xml = create(["Config"=>$config]);
eq("only paths on a disk or pool that is not there change",["/mnt/user/appdata/app","/mnt/cache/movies","/mnt/disk1/tv","/mnt/cache/fast","/mnt/remotes/nas/share","/var/log/app","/mnt/disk2/x"],$values($xml));
eq("the default changes as well","/mnt/cache/movies",(string)$xml->Config[1]['Default']);
$xml = create(["Data"=>["Volume"=>[["HostDir"=>"/mnt/disk9/a","ContainerDir"=>"/a"],["HostDir"=>"/mnt/disk1/b","ContainerDir"=>"/b"]]]]);
eq("version 1 template: a disk that is not there is replaced by the cache pool",["/mnt/cache/a","/mnt/disk1/b"],[(string)$xml->Data->Volume[0]->HostDir,(string)$xml->Data->Volume[1]->HostDir]);
disks("disk1","-disk2","nvme");
eq("without a pool named cache, another pool is used",["/mnt/user/appdata/app","/mnt/nvme/movies","/mnt/disk1/tv","/mnt/nvme/fast"],array_slice($values(create(["Config"=>$config])),0,4));
$volume = ["Data"=>["Volume"=>["HostDir"=>"/mnt/disk2/a","ContainerDir"=>"/a"]]];
eq("version 1 template: or by another pool, also with a single path","/mnt/nvme/a",(string)create($volume)->Data->Volume->HostDir);
disks("disk1","-disk2");
eq("without a pool, a disk is used","/mnt/disk1/movies",$values(create(["Config"=>$config]))[1]);
eq("version 1 template: or by a disk when there is no pool","/mnt/disk1/a",(string)create($volume)->Data->Volume->HostDir);
$volume['Data']['Volume']['HostDir'] = "/mnt/user/a";
eq("version 1 template: user shares are on","/mnt/user/a",(string)create($volume)->Data->Volume->HostDir);
boxFile("/var/local/emhttp/var.ini","shareUser=\"-\"\n");
eq("version 1 template: user shares are off","/mnt/disk1/a",(string)create($volume)->Data->Volume->HostDir);
eq("without user shares, their paths go to a disk","/mnt/disk1/appdata/app",$values(create(["Config"=>$config]))[0]);
boxFile("/var/local/emhttp/var.ini","shareUser=\"e\"\n");

// A path that is only the disk or pool, and names that look like another disk
disks("disk1","-cache","paritypool","mydisks","flash");
$path = fn(string $value) => $values(create(["Config"=>[pathSetting("/x",$value)]]))[0];
$volumePath = fn(string $value) => (string)create(["Data"=>["Volume"=>[["HostDir"=>$value,"ContainerDir"=>"/x"]]]])->Data->Volume->HostDir;
foreach ([
	"/mnt/cache"          => "/mnt/paritypool",
	"/mnt/cache/"         => "/mnt/paritypool/",
	"/mnt/cache/a/b"      => "/mnt/paritypool/a/b",
	"/mnt/cached/a"       => "/mnt/paritypool/a",
	"/x/mnt/cache/a"      => "/x/mnt/cache/a",
	"/mnt/paritypool/a"   => "/mnt/paritypool/a",
	"/mnt/mydisks/a"      => "/mnt/mydisks/a",
	"/mnt/disk1/a"        => "/mnt/disk1/a",
	"/mnt/disks/a"        => "/mnt/disks/a",
	"/mnt/remotes/a"      => "/mnt/remotes/a",
	"/mnt/addons/a"       => "/mnt/addons/a",
	"/mnt/rootshare/a"    => "/mnt/rootshare/a",
	"/mnt/user/a"         => "/mnt/user/a",
	"/mnt"                => "/mnt",
	"//mnt/cache/a"       => "/mnt/paritypool/a",
	"/mnt/user "          => "/mnt/user",
] as $asked => $expected) eq("$asked, in both versions of a template",[$expected,$expected],[$path($asked),$volumePath($asked)]);
eq("user0 is not there without an array","/mnt/paritypool/a",$path("/mnt/user0/a"));
mounted("shfs /mnt/user0 fuse.shfs rw 0 0\n/dev/sdb1 /mnt/custom xfs rw 0 0\n//nas/share /mnt/deep/share cifs rw 0 0\n");
eq("what is mounted stays",["/mnt/user0/a","/mnt/custom/a","/mnt/deep/share/a"],array_map($path,["/mnt/user0/a","/mnt/custom/a","/mnt/deep/share/a"]));
disks("parity","flash");
eq("without any pool or disk nothing changes","/mnt/cache/a",$path("/mnt/cache/a"));

// disks.ini also has the other devices of a pool, empty slots, and the boot pool. Those are no folders in /mnt
disks("parity","disk1","flash","+flash2");
eq("the second device of the boot pool is not used","/mnt/disk1/a",$path("/mnt/cache/a"));
disks("disk1","-fast","+fast2");
mounted("/dev/x /mnt/fast btrfs rw 0 0\n");
eq("a pool with an empty first slot",["/mnt/fast/a","/mnt/fast/a"],[$path("/mnt/cache/a"),$volumePath("/mnt/cache/a")]);
disks("disk1","cache","+cache2");
eq("the second device of a pool is not a folder","/mnt/cache/a",$path("/mnt/cache2/a"));
disks("+cache","disk1");
eq("a pool that is not mounted is not used","/mnt/disk1/a",$path("/mnt/cache/a"));
mounted("overlay /mnt/cache/system/docker/merged overlay rw 0 0\n");
eq("also not when something in it is mounted","/mnt/disk1/a",$path("/mnt/other/a"));
mounted("//nas/share /mnt/deep/my\\040share cifs rw 0 0\n");
foreach ([
	"/mnt/cache/a"                        => "/mnt/disk1/a",
	"/mnt/Cache/a"                        => "/mnt/disk1/a",
	"/mnt/cache/system/docker/mergedx"    => "/mnt/disk1/system/docker/mergedx",
	"/mnt/cache/system/docker/merged"     => "/mnt/cache/system/docker/merged",
	"/mnt/Cache/system/docker/merged/a"   => "/mnt/cache/system/docker/merged/a",
	"/mnt/deep/my share/a"                => "/mnt/deep/my share/a",
	"/mnt/deep//my share//a"              => "/mnt/deep/my share/a",
	"/mnt/deep/a"                         => "/mnt/disk1/a",
] as $asked => $expected) eq("$asked, next to a mount in a folder that is not mounted",[$expected,$expected],[$path($asked),$volumePath($asked)]);
disks("disk1","tank");
mounted("tank/appdata /mnt/tank/appdata zfs rw 0 0\n");
eq("a pool with datasets is used","/mnt/tank/a",$path("/mnt/other/a"));
disks("a","cache","-disk3");
mounted("/dev/md3p1 /mnt/disk3 xfs rw 0 0\n");
eq("the pool named cache comes first","/mnt/cache/a",$path("/mnt/other/a"));
eq("a missing disk that the parity emulates stays","/mnt/disk3/a",$path("/mnt/disk3/a"));
foreach (["/mnt/User/Media"=>"/mnt/user/Media","/mnt/Disk3/tv"=>"/mnt/disk3/tv","/mnt/Disks/usb"=>"/mnt/disks/usb","/mnt/CACHE"=>"/mnt/cache"] as $asked => $expected)
	eq("$asked only differs in capitals",[$expected,$expected],[$path($asked),$volumePath($asked)]);

// The appdata folder from the Docker settings
disks("disk1","cache");
$one = ["Config"=>pathSetting("/config","/mnt/user/appdata/one")]; // also a template with a single setting
foreach (["/mnt/cache/docker/"=>"/mnt/cache/docker/one","/mnt/cache/docker"=>"/mnt/cache/docker/one",""=>"/mnt/user/appdata/one"] as $setting => $expected) {
	boxFile("/boot/config/docker.cfg","DOCKER_APP_CONFIG_PATH=\"$setting\"\n");
	$xml = create($one);
	eq("the appdata folder is '$setting'",[$expected,$expected,$expected],[$values($xml)[0],(string)$xml->Config['Default'],$volumePath("/mnt/user/appdata/one")]);
}
boxFile("/boot/config/docker.cfg","DOCKER_APP_CONFIG_PATH=\"/mnt/cache/docker/\"\n");
eq("only that folder, at the start of the path",["/mnt/cache/docker","/mnt/user/appdata2/x","/x/mnt/user/appdata/x"],array_map($path,["/mnt/user/appdata","/mnt/user/appdata2/x","/x/mnt/user/appdata/x"]));
boxFile("/boot/config/docker.cfg","DOCKER_ENABLED=\"yes\"\n");
eq("the appdata folder was never set","/mnt/user/appdata/one",$values(create($one))[0]);
boxFile("/boot/config/docker.cfg","DOCKER_APP_CONFIG_PATH=\"/mnt/user/appdata/\"\n");

// A folder that exists with other capitals is used, because Linux would make a second one
mkdir(box("/shares/Media/TV"),0777,true);
$xml = create(["Config"=>[pathSetting("/tv",box("/shares/media/tv/new")),["@attributes"=>["Name"=>"d","Type"=>"Path","Target"=>"/d","Default"=>box("/shares/MEDIA")],"value"=>""]]]);
eq("a folder with other capitals",[box("/shares/Media/TV/new"),box("/shares/Media")],[$values($xml)[0],(string)$xml->Config[1]['Default']]);

eq("also in a version 1 template",box("/shares/Media/TV/new"),$volumePath(box("/shares/media/tv/new")));
mkdir(box("/shares/season/1"),0777,true);
eq("a folder that is only the same as a number is another folder",box("/shares/season/01/new"),$path(box("/shares/season/01/new")));

// Only a disk where capitals matter can have these three
foreach (["MEDIA","Media","media"] as $name) @mkdir(box("/three/$name"),0777,true);
if ( count(scandir(box("/three"))) === 5 )
	foreach (["MEDIA","Media","media"] as $name) eq("three folders with different capitals: $name",box("/three/$name/x"),$path(box("/three/$name/x")));

// Networks
eq("bridge and host stay",["bridge","host"],[(string)create(["Network"=>"bridge"])->Network,(string)create(["Network"=>"host"])->Network]);
eq("a network that is not there, on a server without br0","eth0",(string)create(["Network"=>"br1"])->Network);
mkdir(box("/sys/class/net/br0"),0777,true);
eq("a network that is not there, on a server with br0","br0",(string)create(["Network"=>"br1"])->Network);
mkdir(box("/sys/class/net/br1"),0777,true);
eq("a network that is there stays","br1",(string)create(["Network"=>"br1"])->Network);

// Names
boxFile("/boot/config/plugins/dockerMan/templates-user/my-New-App.xml");
boxFile("/boot/config/plugins/dockerMan/templates-user/my-New-App-1.xml");
eq("a second copy gets a name that is free","New-App-1-1",(string)create([],"second")->Name);
eq("a normal install keeps the name of the saved template","New-App",(string)create([])->Name);

// Tailscale needs a folder that is kept. CA suggests one when there is no /config.
$caSettings['unRaidVersion'] = "7.1.0";
$fallback = fn($xml) => $xml->xpath("//Config[@Target='CA_TS_FALLBACK_DIR']");
$app = ["Config"=>[pathSetting("/appdata","/mnt/user/appdata/app"),pathSetting("/x","/mnt/disk1/x")]];
eq("Tailscale is not installed: no folder is added",[],$fallback(create($app)));
boxFile("/var/log/plugins/tailscale.plg");
clearstatcache();
eq("Tailscale is installed: the folder is added","/appdata",(string)($fallback(create($app))[0] ?? ""));
$single = create(["Config"=>pathSetting("/appdata","/mnt/user/appdata/app")]);
eq("also next to a single setting",["/mnt/user/appdata/app","/appdata"],$values($single));
eq("not when the app has /config",[],$fallback(create(["Config"=>[pathSetting("/config","/mnt/user/appdata/app")]])));
$caSettings['unRaidVersion'] = "6.12.10";
eq("not on an Unraid without Tailscale support",[],$fallback(create($app)));

// Problems
ok("no file name is an error",isset(request("createXML",[])['error']));
ok("an app that is not in the feed is an error",isset(request("createXML",["xml"=>"/not/there.xml"])['error']));
$mine = boxFile("/boot/config/plugins/dockerMan/templates-user/my-mine.xml","<Container><Name>mine</Name></Container>");
eq("a template of the user is not changed",["ok","<Container><Name>mine</Name></Container>"],[request("createXML",["xml"=>$mine])['status'],file_get_contents($mine)]);
$GLOBALS['templates'] = [];
unlink($caPaths['community-templates-info']);
ok("no feed is an error",isset(request("createXML",["xml"=>"/x.xml"])['error']));

suite_done();
