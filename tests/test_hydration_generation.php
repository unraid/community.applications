<?php
require_once __DIR__.'/load_functions.php';
caTestLoadFunctions('include/exec.php', ['hydrateFullFeedLocked', 'publishFullFeed', 'hydrateFullFeed', 'createXML']);
$dir=sys_get_temp_dir().'/ca-hydration-'.bin2hex(random_bytes(6));mkdir($dir);
define('CA_PATHS',['community-templates-info-full'=>$dir.'/full','lastUpdated-old'=>$dir.'/generation']);
function caWithFeedLock($work, $waitSeconds = 60) {$GLOBALS['publishWait']=$waitSeconds;return $work();}
function caFeedPath($key) {return 'fixture';}
function download_json(...$args) {
 usleep((int)($GLOBALS['downloadSeconds']*1000000));$GLOBALS['downloads']++;$GLOBALS['downloadTimeout']=$args[2];
 if ($GLOBALS['generationDuringDownload']) $GLOBALS['generation']=$GLOBALS['generationDuringDownload'];
 return $GLOBALS['feed'];
}
function readJsonFile($path) {return $GLOBALS['generation']==='wiped' ? [] : ['last_updated_timestamp'=>$GLOBALS['generation']];}
function processApplicationFeed(...$args) {
 if (!$GLOBALS['mayPublish']) throw new RuntimeException('Mismatched feed must not publish');
 return true;
}
function moderateTemplates() {}
function writeJsonFile(...$args) {return $GLOBALS['canWrite'];}
$templates=[];$canWrite=true;$downloadSeconds=0;$generation=1;$downloads=0;$generationDuringDownload=0;$mayPublish=false;
function hydrateFullFeedWork($waitSeconds = 60) {$GLOBALS['hydrateWait']=$waitSeconds;return 'refresh_required';}
function postReturn($result) {$GLOBALS['response']=$result;}
function tr($text) {return $text;}
try {
 foreach ([false, [], ['last_updated_timestamp'=>2,'applist'=>[]], ['applist'=>[['Name'=>'Example']]]] as $feed) {
  if (hydrateFullFeedLocked(microtime(true)+600) !== 'failed') throw new RuntimeException('Failed or invalid download must not request a mismatch reload');
 }
 $feed=['last_updated_timestamp'=>2,'applist'=>[['Name'=>'Example']]];
 if (hydrateFullFeedLocked(microtime(true)+600) !== 'refresh_required') throw new RuntimeException('Mismatch must request refresh');
 if ($downloads!==5) throw new RuntimeException('A mismatch with no refresh underneath must not download again');
 if (file_exists(CA_PATHS['community-templates-info-full'])) throw new RuntimeException('Mismatch published cache');
 createXML();
 if (($GLOBALS['response']['feedMismatch']??false)!==true) throw new RuntimeException('Install must request reload');
 hydrateFullFeed();
 if (($GLOBALS['response']['feedMismatch']??false)!==true) throw new RuntimeException('Background hydration must request reload');
 $generationDuringDownload=3;$downloads=0;
 if (hydrateFullFeedLocked(microtime(true)+600) !== 'refresh_required' || $downloads!==2) throw new RuntimeException('A feed refreshed underneath must be retried once only');
 $generation=1;$generationDuringDownload=2;$mayPublish=true;
 if (hydrateFullFeedLocked(microtime(true)+600) !== 'ok') throw new RuntimeException('A download matching the refreshed feed must publish');
 $canWrite=false;
 if (hydrateFullFeedLocked(microtime(true)+600) !== 'failed') throw new RuntimeException('A cache that was not written must not be reported as ready');
 $canWrite=true;
 $generation=1;$downloads=0;$mayPublish=false;$feed['last_updated_timestamp']=9;
 $generationDuringDownload='wiped';
 if (hydrateFullFeedLocked(microtime(true)+600) !== 'refresh_required' || $downloads!==1) throw new RuntimeException('A cleared cache leaves nothing to match, so it must not download again');
 if ($hydrateWait!==600 || $publishWait<590 || $publishWait>600) throw new RuntimeException('Both waits must outlast another tab\'s download');
 $generation=1;$generationDuringDownload=3;$downloads=0;
 if (hydrateFullFeedLocked(microtime(true)-1) !== 'failed' || $downloads!==0) throw new RuntimeException('A request out of time must not download');
 $downloadSeconds=0.6;
 hydrateFullFeedLocked(microtime(true)+1.5);
 if ($downloads!==1 || $downloadTimeout!==1 || $publishWait>0.9) throw new RuntimeException('A late download must not wait or retry past the limit');
 echo "PASS: mismatch prevents publication and requests reload for Install and background hydration\n";
} finally {rmdir($dir);}
