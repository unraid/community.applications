<?php
require_once __DIR__.'/load_functions.php';
$tmp = sys_get_temp_dir().'/ca-home-'.getmypid();
mkdir($tmp);
define('CA_PATHS', ['appOfTheDay'=>"$tmp/random.json", 'home-sections'=>"$tmp/home.json"]);
function readJsonFile($path) { return is_file($path) ? json_decode(file_get_contents($path), true) : []; }
function writeJsonFile($path, $value) { file_put_contents($path, json_encode($value)); }
function getPost($name, $default) { return $_POST[$name] ?? $default; }
function postReturn($value) { $GLOBALS['response'] = $value; }
function my_display_apps($display, ...$args) { return json_encode(array_column($display, 'ID')); }
function mySort($a, $b) { return $b['FirstSeen'] <=> $a['FirstSeen']; }
function verify($condition, $message) { if (!$condition) throw new RuntimeException($message); }
caTestLoadFunctions('include/exec.php', ['appOfDay', 'checkRandomApp', 'display_home_section']);
$GLOBALS['caSettings'] = ['startup'=>'onlynew', 'hideIncompatible'=>'true', 'hideDeprecated'=>'true'];
$file = [];
for ($i=1; $i<=19; $i++) $file[$i] = ['ID'=>$i, 'Name'=>"App $i", 'FirstSeen'=>1600000000+$i, 'Compatible'=>true, 'Displayable'=>true, 'Blacklist'=>false, 'Deprecated'=>false];
$file[19]['Blacklist'] = true;
try {
 verify(appOfDay($file) === [18,17,16,15,14,13], 'Default callers still get six');
 $ids = appOfDay($file, null);
 verify($ids === range(18,1), 'Home keeps every eligible ID in sorted order');
 $GLOBALS['caSettings']['startup'] = 'random';
 writeJsonFile(CA_PATHS['appOfTheDay'], [3,1,2,4,5,6]);
 $random = appOfDay($file, null);
 verify(array_slice($random,0,6) === [3,1,2,4,5,6], 'Daily random prefix stays stable');
 verify(count($random) === 18 && count(array_unique($random)) === 18, 'Daily random extends without duplicates');
 verify(appOfDay($file, null) === $random, 'Cached random order survives the next Home render');
 $GLOBALS['templates'] = $file;
 writeJsonFile(CA_PATHS['home-sections'], ['generation'=>'current', 'sections'=>['onlynew'=>array_slice($ids,0,17)]]);
 $all = [];
 foreach ([0,6,12] as $offset) {
  $_POST = ['section'=>'onlynew','generation'=>'current','offset'=>$offset];
  display_home_section();
  $result = $GLOBALS['response'];
  $all = array_merge($all,json_decode($result['display'],true));
  verify($result['offset'] === min($offset+6,17), 'Bounded cursor advances through final partial batch');
 }
 verify($all === array_slice($ids,0,17), 'Paging uses saved ordering without repeats or omissions');
 $_POST = ['section'=>'onlynew','generation'=>'current','offset'=>2,'limit'=>999];
 display_home_section();
 verify(count(json_decode($GLOBALS['response']['display'],true)) === 12, 'Server caps virtual windows at twelve');
 verify($GLOBALS['response']['offset'] === 14, 'Window supports arbitrary cached ID offsets');
 unset($_POST['limit']); $_POST['offset'] = 12;
 $_POST['generation'] = 'old'; display_home_section();
 verify($GLOBALS['response'] === ['stale'=>true], 'Reject previous Home generation');
 $_POST['generation'] = 'current'; unset($GLOBALS['templates'][6]); display_home_section();
 verify($GLOBALS['response'] === ['stale'=>true], 'Reject IDs removed from feed');
 echo "Home section assertions passed\n";
} finally {
 foreach (glob("$tmp/*") as $path) unlink($path);
 rmdir($tmp);
}
