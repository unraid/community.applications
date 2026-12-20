<?php
require_once __DIR__.'/load_functions.php';
caTestLoadFunctions('include/exec.php', ['hydrateFullFeedLocked', 'publishFullFeed', 'hydrateFullFeed', 'createXML']);
$dir=sys_get_temp_dir().'/ca-hydration-'.bin2hex(random_bytes(6));mkdir($dir);
define('CA_PATHS',['community-templates-info-full'=>$dir.'/full','lastUpdated-old'=>$dir.'/generation']);
function caWithFeedLock($work) {return $work();}
function caFeedPath($key) {return 'fixture';}
function download_json(...$args) {
 $GLOBALS['downloads']++;
 if ($GLOBALS['generationDuringDownload']) $GLOBALS['generation']=$GLOBALS['generationDuringDownload'];
 return $GLOBALS['feed'];
}
function readJsonFile($path) {return ['last_updated_timestamp'=>$GLOBALS['generation']];}
function processApplicationFeed(...$args) {
 if (!$GLOBALS['mayPublish']) throw new RuntimeException('Mismatched feed must not publish');
 return true;
}
function moderateTemplates() {}
function writeJsonFile(...$args) {}
$templates=[];$generation=1;$downloads=0;$generationDuringDownload=0;$mayPublish=false;
function hydrateFullFeedWork() {return 'refresh_required';}
function postReturn($result) {$GLOBALS['response']=$result;}
function tr($text) {return $text;}
try {
 foreach ([false, [], ['last_updated_timestamp'=>2,'applist'=>[]], ['applist'=>[['Name'=>'Example']]]] as $feed) {
  if (hydrateFullFeedLocked() !== 'failed') throw new RuntimeException('Failed or invalid download must not request a mismatch reload');
 }
 $feed=['last_updated_timestamp'=>2,'applist'=>[['Name'=>'Example']]];
 if (hydrateFullFeedLocked() !== 'refresh_required') throw new RuntimeException('Mismatch must request refresh');
 if ($downloads!==5) throw new RuntimeException('A mismatch with no refresh underneath must not download again');
 if (file_exists(CA_PATHS['community-templates-info-full'])) throw new RuntimeException('Mismatch published cache');
 createXML();
 if (($GLOBALS['response']['feedMismatch']??false)!==true) throw new RuntimeException('Install must request reload');
 hydrateFullFeed();
 if (($GLOBALS['response']['feedMismatch']??false)!==true) throw new RuntimeException('Background hydration must request reload');
 $generationDuringDownload=3;$downloads=0;
 if (hydrateFullFeedLocked() !== 'refresh_required' || $downloads!==2) throw new RuntimeException('A feed refreshed underneath must be retried once only');
 $generation=1;$generationDuringDownload=2;$mayPublish=true;
 if (hydrateFullFeedLocked() !== 'ok') throw new RuntimeException('A download matching the refreshed feed must publish');
 echo "PASS: mismatch prevents publication and requests reload for Install and background hydration\n";
} finally {rmdir($dir);}
