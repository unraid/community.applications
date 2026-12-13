<?php
require_once __DIR__.'/load_functions.php';
caTestLoadFunctions('include/exec.php', ['hydrateFullFeedLocked', 'hydrateFullFeed', 'createXML']);
$dir=sys_get_temp_dir().'/ca-hydration-'.bin2hex(random_bytes(6));mkdir($dir);
define('CA_PATHS',['community-templates-info-full'=>$dir.'/full','lastUpdated-old'=>$dir.'/generation']);
function randomFile() {return $GLOBALS['dir'].'/download';}
function caFeedPath($key) {return 'fixture';}
function download_json(...$args) {return $GLOBALS['feed'];}
function readJsonFile($path) {return ['last_updated_timestamp'=>1];}
function processApplicationFeed(...$args) {throw new RuntimeException('Mismatched feed must not publish');}
function hydrateFullFeedWork() {return 'refresh_required';}
function postReturn($result) {$GLOBALS['response']=$result;}
function tr($text) {return $text;}
try {
 foreach ([false, [], ['last_updated_timestamp'=>2,'applist'=>[]], ['applist'=>[['Name'=>'Example']]]] as $feed) {
  if (hydrateFullFeedLocked() !== 'failed') throw new RuntimeException('Failed or invalid download must not request a mismatch reload');
 }
 $feed=['last_updated_timestamp'=>2,'applist'=>[['Name'=>'Example']]];
 if (hydrateFullFeedLocked() !== 'refresh_required') throw new RuntimeException('Mismatch must request refresh');
 if (file_exists(CA_PATHS['community-templates-info-full'])) throw new RuntimeException('Mismatch published cache');
 createXML();
 if (($GLOBALS['response']['feedMismatch']??false)!==true) throw new RuntimeException('Install must request reload');
 hydrateFullFeed();
 if (($GLOBALS['response']['feedMismatch']??false)!==true) throw new RuntimeException('Background hydration must request reload');
 echo "PASS: mismatch prevents publication and requests reload for Install and background hydration\n";
} finally {rmdir($dir);}
