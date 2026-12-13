<?php
require_once __DIR__.'/load_functions.php';
caTestLoadFunctions('include/exec.php',['force_update_locked']);
define('CA_PATHS',['lastUpdated-old'=>'fixture','haveTemplates'=>'fixture']);
class ForceUpdateHelpers {
 static function fetchLatestUpdateMetadata(){return ['last_updated_timestamp'=>$GLOBALS['latest']];}
 static function shouldRefreshTemplates($a,$b){return $a['last_updated_timestamp']!==$b['last_updated_timestamp'];}
 static function resetTemplatesCache(){$GLOBALS['available']=false;}
 static function templatesAvailable(){return $GLOBALS['available'];}
 static function buildUpdateScript(){return '';}
}
function getGlobals(){$GLOBALS['templates']=['Example'];}
function readJsonFile($path){return ['last_updated_timestamp'=>1];}
function debug($text){}
function getPost($key,$default){return $GLOBALS['force']?'true':'false';}
function DownloadApplicationFeed(){$GLOBALS['downloads']++;$GLOBALS['available']=true;return true;}
function moderateTemplates(){}
function writeGlobals($templates){}
function ensureTabRegistered(){}
function postReturn($result){$GLOBALS['response']=$result;}
foreach ([1,INF] as $latest) foreach ([false,true] as $force) {
 $available=true;$downloads=0;
 force_update_locked();
 if ($downloads!==($force?1:0)) throw new RuntimeException('Mismatch reload must download despite unchanged or unavailable metadata');
 if (($response['status']??'')!=='ok') throw new RuntimeException('Refresh must complete');
}
echo "PASS: explicit mismatch recovery refreshes unchanged/unavailable metadata; ordinary refresh preserves cache\n";
