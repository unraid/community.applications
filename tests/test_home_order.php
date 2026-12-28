<?php
/* Home row order: normalization, saving with the other settings, and the Featured lookup. */
require_once __DIR__.'/chatty.php';
require_once __DIR__.'/load_functions.php';
$tmp = sys_get_temp_dir().'/ca-home-order-'.getmypid();
mkdir($tmp);
define('CA_PATHS', ['pluginSettings'=>"$tmp/ca.cfg", 'tempFiles'=>"$tmp/cache/files", 'haveTemplates'=>"$tmp/ready"]);
function ca_file_put_contents($path, $value, $flags = 0) { return file_put_contents($path, $value, $flags); }
function getPost($name, $default) { return $_POST[$name] ?? $default; }
function postReturn($value) { $GLOBALS['response'] = $value; }
function tr($text) { return $text; }
function caIsAdmin() { return false; }
function verify($condition, $message) { CATest::must($message, (bool)$condition); }
caTestLoadFunctions('include/helpers.php', ['caHomeSections', 'caHomeSectionOrder', 'caIniScalar', 'write_ini_file']);
caTestLoadFunctions('include/exec.php', ['saveSettings', 'feedHasFeatured']);
$default = 'featured,onlynew,spotlight,trending,topperforming,topPlugins,random';
$reverse = implode(',', array_reverse(explode(',', $default)));
$order = function($saved) { return implode(',', caHomeSectionOrder($saved)); };
$GLOBALS['caSettings'] = [];
try {
 verify(implode(',', caHomeSectionOrder()) === $default, 'No saved setting uses the default order');
 verify($order('') === $default, 'An empty setting uses the default order');
 verify($order('nope,<b>') === $default, 'Unknown rows are dropped');
 verify($order($reverse) === $reverse, 'A full saved order is kept');
 verify($order("random,random,$default") === 'random,featured,onlynew,spotlight,trending,topperforming,topPlugins', 'Repeated rows are dropped');
 verify($order('random,spotlight,featured,onlynew,topperforming,topPlugins') === 'random,spotlight,trending,featured,onlynew,topperforming,topPlugins', 'A missing row follows the row it normally follows');
 $GLOBALS['caSettings'] = ['homeSectionOrder'=>$reverse];
 verify(implode(',', caHomeSectionOrder()) === $reverse, 'The saved setting is used');

 file_put_contents(CA_PATHS['pluginSettings'], "dev=\"yes\"\r\nfavourite=\"Bob*s Repo\"");
 $_POST = ['homeSectionOrder'=>$reverse, 'updateCheck'=>'no'];
 saveSettings();
 $cfg = parse_ini_file(CA_PATHS['pluginSettings'], false, INI_SCANNER_RAW);
 verify($GLOBALS['response'] === ['ok'=>true], 'Saving succeeds');
 verify($cfg['homeSectionOrder'] === $reverse && $cfg['updateCheck'] === 'no', 'The order is saved with the other settings');
 verify($cfg['favourite'] === 'Bob*s Repo' && $cfg['dev'] === 'yes', 'Other saved keys are kept');
 $_POST = ['updateCheck'=>'yes'];
 saveSettings();
 verify(parse_ini_file(CA_PATHS['pluginSettings'])['homeSectionOrder'] === $reverse, 'The order is kept when it is not posted');
 $_POST = ['homeSectionOrder'=>"bad\",\nevil=\"1"];
 saveSettings();
 $cfg = parse_ini_file(CA_PATHS['pluginSettings']);
 verify($cfg['homeSectionOrder'] === '' && !isset($cfg['evil']), 'A crafted order cannot write other settings');

 $_POST = ['homeSectionOrder'=>$default];
 saveSettings();
 verify(parse_ini_file(CA_PATHS['pluginSettings'])['homeSectionOrder'] === '', 'The default order is saved as empty');

 /* The row types are listed in three places; a new row must be added to each. */
 $types = array_column(caHomeSections(), 'type');
 verify(array_merge(['featured'], $types) === explode(',', $default), 'The default order covers every Home row');
 $skin = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin.html');
 preg_match('/\$caHomeMenuItems = \[(.*?)\n\s*\];/s', $skin, $menu);
 preg_match_all("/^\s*'(\w+)' =>/m", $menu[1] ?? '', $keys);
 verify($keys[1] === $types, 'The Home menu covers every Home row');

 foreach ([[[], false], [[['Featured'=>false], []], false], [[[], ['Featured'=>true]], true]] as [$templates, $expected]) {
  $GLOBALS['templates'] = $templates;
  feedHasFeatured();
  verify($GLOBALS['response'] === ['featured'=>$expected], 'Featured lookup matches the feed');
 }
 echo "home order: all assertions passed\n";
} finally {
 array_map('unlink', glob("$tmp/*"));
 rmdir($tmp);
}
