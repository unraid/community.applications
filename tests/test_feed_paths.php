<?php
require_once __DIR__.'/chatty.php';
error_reporting(E_ALL);
set_error_handler(function($severity,$message) { if (error_reporting() & $severity) throw new Exception($message); });
$dir=sys_get_temp_dir().'/ca-path-test-'.getmypid(); mkdir($dir);
$paths=['templates-community'=>$dir];
foreach(['currentServer','lastUpdated-old','ignoredRepos','invalidXML_txt','categoryList','repositoryList','extraBlacklist','extraDeprecated'] as $key) $paths[$key]="$dir/$key";
define('CA_PATHS',$paths);
function ca_file_put_contents($p,$v) {}
function writeJsonFile($p,$v) {}
function readJsonFile($p,$d=[]) {return $d;}
function fixTemplates($o) {return $o;}
function updatePluginSupport($templates) {}
function tr($s) {return $s;}
function check($v,$s) {CATest::must($s, (bool)$v);}
function runFeed($entries) {processApplicationFeed(['applist'=>$entries,'categories'=>[], 'repositories'=>[], 'blacklisted'=>[], 'deprecated'=>[]], 'test'); return array_values($GLOBALS['templates']);}
require_once __DIR__.'/load_functions.php';
caTestLoadFunctions('include/exec.php', ['processApplicationFeed']);
caTestLoadFunctions('include/helpers.php', ['alphaNumeric', 'getAuthor', 'caNetworkWarning', 'caRemoveNetworkWarning']);
$fixture = [
 ['Name'=>'weechat','Repo'=>'Example','Repository'=>'weechat/weechat:latest','Deprecated'=>true],
 ['Name'=>'weechat','Repo'=>'Example','Repository'=>'weechat/weechat:latest','Deprecated'=>false],
];
$out=runFeed($fixture);
check(basename($out[0]['Path'])==='weechat-weechat-latest.xml' && basename($out[1]['Path'])==='weechat-weechat-latest-1.xml','WeeChat entries receive separate paths');
check($out[0]['Deprecated']===true && $out[1]['Deprecated']===false,'Distinct deprecation metadata retained');
$dup=$fixture[0]; $suffix=$dup; $suffix['Repository']='weechat/weechat:latest-1';
$out=runFeed([$dup,$suffix,$dup,$dup]);$assigned=array_column($out,'Path');
check(count(array_unique($assigned))===4 && basename($assigned[2])==='weechat-weechat-latest-2.xml' && basename($assigned[3])==='weechat-weechat-latest-3.xml','Repeated collisions skip already-used suffixes');
mkdir(dirname($assigned[0]),0777,true);touch($assigned[0]);
check(array_column(runFeed([$dup,$suffix,$dup,$dup]),'Path')===$assigned,'Paths remain stable on reprocessing with existing XML');
$branched=$fixture[0]; $branched['Overview']='Example';
$branched['Branch']=[['Tag'=>'preview','Path'=>'feed-supplied.xml','ID'=>900,'Displayable'=>true,'RepoName'=>'override']];
$branches=runFeed([$branched]);
check($branches[1]['Path']===$dir.'/1.xml' && $branches[1]['ID']===1 && $branches[1]['Displayable']===false && $branches[1]['RepoName']==='Example', 'Branch metadata cannot replace generated fields');
$warned=$fixture[0]; $warned['CAComment']=caNetworkWarning();
$out=runFeed([$warned]);
check($out[0]['CAComment']==='' && $out[0]['CustNet']===true, 'Feed processing takes the custom network warning out of CAComment');
$warned['CAComment']="Runs privileged. ".caNetworkWarning();
$out=runFeed([$warned]);
check(trim($out[0]['CAComment'])==='Runs privileged.', 'Feed processing keeps the other comments of an app');
unlink($assigned[0]);rmdir(dirname($assigned[0]));rmdir($dir);
