<?php
require_once __DIR__.'/chatty.php';
$dir = sys_get_temp_dir().'/ca-format-test-'.getmypid(); mkdir($dir);
define('CA_PATHS', ['caAdmin'=>"$dir/admin", 'jsonFormat'=>"$dir/json", 'pluginSettings'=>"$dir/settings.cfg", 'community-templates-info'=>"$dir/templates", 'community-templates-info-old'=>"$dir/legacy"]);
function debug($s) {}
function getPost($key,$default=null) {return $_POST[$key] ?? $default;}
function postReturn($result) {$GLOBALS['response']=$result;}
function write_ini_file($path,$cfg) {$GLOBALS['savedCfg']=$cfg;}
function ca_file_put_contents($path,$data) {return file_put_contents($path,$data);}
function check($test,$message) {CATest::must($message, (bool)$test);}
require_once __DIR__.'/load_functions.php';
caTestLoadFunctions('include/helpers.php', ['caIsAdmin','writeJsonFile','readJsonFile']);
caTestLoadFunctions('include/exec.php', ['saveSettings']);
$GLOBALS['caSettings']=['dev'=>'yes']; touch(CA_PATHS['caAdmin']);
$sample=['hello'=>['world'=>123]]; $file="$dir/output";
writeJsonFile($file,$sample); check(file_get_contents($file)===serialize($sample),'Serialized by default');
$_POST=['fileFormat'=>'JSON']; saveSettings(); check(is_file(CA_PATHS['jsonFormat']),'JSON apply creates marker'); check(!isset($GLOBALS['savedCfg']['fileFormat']),'Format excluded from flash cfg');
writeJsonFile($file,$sample); check(file_get_contents($file)===json_encode($sample,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),'Admin JSON is pretty printed'); check(readJsonFile($file)===$sample,'JSON read round trip');
check(writeJsonFile($file,$sample)===true,'A saved file reports success'); check(writeJsonFile(dirname($file),$sample)===false,'A failed write reports failure'); $GLOBALS['caSettings']['dev']='no'; writeJsonFile($file,$sample); check(file_get_contents($file)===serialize($sample),'Non-admin ignores JSON marker');
$_POST=['fileFormat'=>'Serialized']; saveSettings(); check(is_file(CA_PATHS['jsonFormat']),'Non-admin cannot change marker');
$GLOBALS['caSettings']['dev']='yes'; saveSettings(); clearstatcache(); check(!is_file(CA_PATHS['jsonFormat']),'Serialized apply removes marker');
writeJsonFile($file,$sample); check(readJsonFile($file)===$sample,'Serialized read round trip');
unlink(CA_PATHS['caAdmin']); $_POST=['fileFormat'=>'JSON']; saveSettings(); clearstatcache(); check(!is_file(CA_PATHS['jsonFormat']),'Developer without admin cannot enable JSON');
foreach(glob("$dir/*") as $p) unlink($p); rmdir($dir);
