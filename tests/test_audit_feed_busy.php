<?php
require_once __DIR__.'/lib.php';
$dir=sys_get_temp_dir().'/ca-busy-'.bin2hex(random_bytes(6));mkdir($dir,0700);
define('CA_PATHS',['community-templates-info'=>$dir.'/slim','appFeedDownloadError'=>$dir.'/error']);
file_put_contents($dir.'/slim','existing cache');
$GLOBALS['templates']=[['Name'=>'Existing']];
$GLOBALS['caOwnsTemplateLock']=false;
function caWithFeedLock($work) {return false;}
function tr($s) {return $s;}
function checkServerDate() {return true;}
function postReturn($data) {$GLOBALS['response']=$data;}
$root=dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include';
$source=file_get_contents($root.'/exec.php');
preg_match('/^function force_update\\(.*?^}/ms',$source,$match);
eval(str_replace('__DIR__',var_export($root,true),$match[0]));
force_update();
eq('contended writer preserves slim cache', 'existing cache', @file_get_contents($dir.'/slim'));
eq('contended writer preserves templates', [['Name'=>'Existing']], $GLOBALS['templates']);
eq('contended writer reports busy', 'busy', $GLOBALS['response']['status'] ?? null);
eq('contended writer leaves ownership alone', false, $GLOBALS['caOwnsTemplateLock']);
@unlink($dir.'/slim');rmdir($dir);
suite_done();
