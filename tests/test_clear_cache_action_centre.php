<?php
/* After a cache wipe the Action Centre request must wait for the new feed and
   then check that feed, not the empty template list loaded before the wipe. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
$base=sys_get_temp_dir().'/ca-clear-'.bin2hex(random_bytes(6));
$temp=$base.'/ca/tempFiles';
mkdir($temp,0700,true);
define('CA_PATHS',['tempFiles'=>$temp,'community-templates-info'=>$temp.'/slim','haveTemplates'=>$base.'/haveTemplates','updateRunning'=>$base.'/updateRunning']);
file_put_contents($temp.'/slim',json_encode([['Name'=>'Old']]));
touch(CA_PATHS['haveTemplates']);
function readJsonFile($file) {return json_decode(file_get_contents($file),true);}
function getSettings() {}
function debug($s) {}
function postReturn($data) {$GLOBALS['response']=$data;}
function previous_apps($actionCentre) {$GLOBALS['seen']=$GLOBALS['templates'];return [];}
$GLOBALS['waits']=0;
function caTestWait($seconds) {
	if (++$GLOBALS['waits'] > 1) throw new RuntimeException('still waiting after the feed was rebuilt');
	@mkdir(CA_PATHS['tempFiles'],0700,true);
	file_put_contents(CA_PATHS['community-templates-info'],json_encode([['Name'=>'New']]));
	touch(CA_PATHS['haveTemplates']);
}
caTestLoadFunctions('include/helpers.php',['getGlobals']);
caTestLoadFunctions('include/exec.php',['clearTempForReload']);
$source=file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/exec.php');
preg_match('/^function enableActionCentre\(.*?^\}/ms',$source,$match);
eval(str_replace('sleep(5)','caTestWait(5)',$match[0]));

clearTempForReload();
clearstatcache();
eq('cache tree is deleted',false,is_dir(dirname($temp)));
eq('feed ready marker is deleted',false,is_file(CA_PATHS['haveTemplates']));
getGlobals();
eq('reload starts without templates',[],$GLOBALS['templates']);
enableActionCentre();
eq('waits for the rebuilt feed',1,$GLOBALS['waits']);
eq('checks the rebuilt feed',[['Name'=>'New']],$GLOBALS['seen'] ?? null);
exec('rm -rf '.escapeshellarg($base));
suite_done();
