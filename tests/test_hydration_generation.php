<?php
require_once __DIR__.'/chatty.php';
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
 CATest::must('A feed is published only when it matches', (bool)$GLOBALS['mayPublish'], 'Mismatched feed must not publish');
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
  CATest::mustEq('Failed or invalid download must not request a mismatch reload: '.json_encode($feed), 'failed', hydrateFullFeedLocked(microtime(true)+600));
 }
 $feed=['last_updated_timestamp'=>2,'applist'=>[['Name'=>'Example']]];
 CATest::mustEq('Mismatch must request refresh', 'refresh_required', hydrateFullFeedLocked(microtime(true)+600));
 CATest::mustEq('A mismatch with no refresh underneath must not download again', 5, $downloads);
 CATest::must('A mismatch does not publish the cache', !file_exists(CA_PATHS['community-templates-info-full']));
 createXML();
 CATest::mustEq('Install must request reload', true, $GLOBALS['response']['feedMismatch']??false);
 hydrateFullFeed();
 CATest::mustEq('Background hydration must request reload', true, $GLOBALS['response']['feedMismatch']??false);
 $generationDuringDownload=3;$downloads=0;
 CATest::mustEq('A feed refreshed underneath still asks for a refresh when it does not match', 'refresh_required', hydrateFullFeedLocked(microtime(true)+600));
 CATest::mustEq('A feed refreshed underneath must be retried once only', 2, $downloads);
 $generation=1;$generationDuringDownload=2;$mayPublish=true;
 CATest::mustEq('A download matching the refreshed feed must publish', 'ok', hydrateFullFeedLocked(microtime(true)+600));
 $canWrite=false;
 CATest::mustEq('A cache that was not written must not be reported as ready', 'failed', hydrateFullFeedLocked(microtime(true)+600));
 $canWrite=true;
 $generation=1;$downloads=0;$mayPublish=false;$feed['last_updated_timestamp']=9;
 $generationDuringDownload='wiped';
 CATest::mustEq('A cleared cache asks for a refresh', 'refresh_required', hydrateFullFeedLocked(microtime(true)+600));
 CATest::mustEq('A cleared cache leaves nothing to match, so it must not download again', 1, $downloads);
 CATest::mustEq('The hydration wait must outlast another tab\'s download', 600, $hydrateWait);
 CATest::must('The publishing wait must outlast another tab\'s download', $publishWait>=590 && $publishWait<=600, "$publishWait seconds");
 $generation=1;$generationDuringDownload=3;$downloads=0;
 CATest::mustEq('A request out of time fails', 'failed', hydrateFullFeedLocked(microtime(true)-1));
 CATest::mustEq('A request out of time must not download', 0, $downloads);
 $downloadSeconds=0.6;
 hydrateFullFeedLocked(microtime(true)+1.5);
 CATest::mustEq('A late download must not retry past the limit', 1, $downloads);
 CATest::mustEq('A late download only gets the time that is left', 1, $downloadTimeout);
 CATest::must('A late download must not wait to publish past the limit', $publishWait<=0.9, "$publishWait seconds");
 echo "PASS: mismatch prevents publication and requests reload for Install and background hydration\n";
} finally {rmdir($dir);}
