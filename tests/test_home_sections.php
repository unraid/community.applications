<?php
require_once __DIR__.'/chatty.php';
require_once __DIR__.'/load_functions.php';
$tmp = sys_get_temp_dir().'/ca-home-'.getmypid();
mkdir($tmp);
define('CA_PATHS', ['homeSectionIDs'=>"$tmp/ids.json", 'startupDisplayed'=>"$tmp/a", 'community-templates-allSearchResults'=>"$tmp/b", 'community-templates-catSearchResults'=>"$tmp/c", 'community-templates-displayed'=>"$tmp/d"]);
function tr($text) { return $text; }
function readJsonFile($path) { return is_file($path) ? json_decode(file_get_contents($path), true) : []; }
function writeJsonFile($path, $value) { file_put_contents($path, json_encode($value)); }
function getPost($name, $default) { return $_POST[$name] ?? $default; }
function postReturn($value) { $GLOBALS['response'] = $value; }
function my_display_apps($display, ...$args) { return json_encode(array_column($display, 'ID')); }
function caIsDockerRunning() { return true; }
function getAllInfo() { return $GLOBALS['containers']; }
function verify($condition, $message) { CATest::must($message, (bool)$condition); }
caTestLoadFunctions('include/exec.php', ['appOfDay', 'checkRandomApp', 'display_home_section']);
/* Look for installed plugins in the test's own folder. */
preg_match('/^function homeSectionInstalledFilter\(.*?^\}/ms', file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/exec.php'), $source);
eval(str_replace('/var/log/plugins/', "$tmp/installed-", $source[0]));
function checkPluginUpdate($url) { return $GLOBALS['update']; }
function ca_file_put_contents($path, &$value) {}
/** Save lists for the current feed and settings. */
function saveLists($sections) {
 $GLOBALS['generation'] = md5("{$GLOBALS['templatesVersion']}|{$GLOBALS['caSettings']['hideIncompatible']}|{$GLOBALS['caSettings']['hideDeprecated']}");
 writeJsonFile(CA_PATHS['homeSectionIDs'], ['generation'=>$GLOBALS['generation'], 'sections'=>$sections]);
}
require_once dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/get_content_helpers.php';
caTestLoadFunctions('include/helpers.php', ['caHomeSections', 'caHomeSectionOrder', 'startsWith']);
$GLOBALS['caSettings'] = ['startup'=>'onlynew', 'hideIncompatible'=>'true', 'hideDeprecated'=>'true'];
$file = [];
for ($i=1; $i<=19; $i++) $file[$i] = ['ID'=>$i, 'Name'=>"App $i", 'Repository'=>"repo/$i", 'FirstSeen'=>1600000000+$i, 'Compatible'=>true, 'Displayable'=>true, 'Blacklist'=>false, 'Deprecated'=>false];
$file[19]['Blacklist'] = true;
try {
 $GLOBALS['templatesVersion'] = 'feed1';
 $ids = appOfDay($file)['sections']['onlynew'];
 verify($ids === range(18,1), 'Home keeps every eligible ID in sorted order');
 $first = appOfDay($file);
 $random = $first['sections']['random'];
 verify(count($random) === 18 && count(array_unique($random)) === 18, 'Random holds every eligible app once');
 verify(strlen($first['generation']) === 32, 'The lists carry a generation for the page to send back');
 verify(appOfDay([]) === $first, 'The next visit uses the saved lists without reading the feed');
 verify($random !== range(1,18) && $random !== range(18,1), 'Random is mixed up');
 unlink(CA_PATHS['homeSectionIDs']);
 verify(appOfDay($file) === $first, 'Two tabs that make the lists at the same time get the same ones');
 // Hiding an app must not reshuffle the surviving random order.
 $changedFile = $file;
 $changedFile[18]['Deprecated'] = true;
 $changedFile[17]['Compatible'] = false;
 foreach (['hideDeprecated'=>18, 'hideIncompatible'=>17] as $setting => $id) {
  $GLOBALS['caSettings'] = [$setting=>'true'] + ['hideIncompatible'=>'false', 'hideDeprecated'=>'false'];
  $filtered = appOfDay($changedFile);
  verify($filtered['sections']['random'] === array_values(array_diff($random, [$id])), "$setting removes the app and keeps the order of the others");
  verify($filtered['sections']['onlynew'] === array_values(array_diff(range(18,1), [$id])), "$setting removes the app from the other sections");
  $GLOBALS['caSettings'][$setting] = 'false';
  $shown = appOfDay($changedFile);
  verify($shown['sections']['random'] === $random, "Turning $setting off shows the app again");
  verify($shown['generation'] !== $filtered['generation'], "Changing $setting gives a new generation");
 }
 $GLOBALS['caSettings'] = ['startup'=>'onlynew', 'hideIncompatible'=>'true', 'hideDeprecated'=>'true'];
 appOfDay($file);
 $GLOBALS['templatesVersion'] = 'feed2';
 verify(appOfDay([1=>$file[1]])['sections']['onlynew'] === [1], 'Lists saved from another feed are not used');
 verify(appOfDay([])['sections']['onlynew'] === [1], 'The lists of the new feed are saved');
 $GLOBALS['templatesVersion'] = 'feed3';
 verify(appOfDay($file)['sections']['random'] !== $random, 'A new feed gives another random order');
 $saved = file_get_contents(CA_PATHS['homeSectionIDs']);
 $GLOBALS['templatesVersion'] = '';
 verify(appOfDay([2=>$file[2]])['sections']['onlynew'] === [2], 'Lists are not read when the feed version is unknown');
 verify(file_get_contents(CA_PATHS['homeSectionIDs']) === $saved, 'Lists are not saved when the feed version is unknown');

 // Every section rule, in one feed.
 $app = fn($id, $more) => $more + ['ID'=>$id, 'Name'=>"App $id", 'Repository'=>"repo/$id", 'FirstSeen'=>1, 'Compatible'=>true, 'Displayable'=>true, 'Blacklist'=>false, 'Deprecated'=>false];
 $busy = ['trending'=>1.5, 'topTrending'=>1, 'downloads'=>200000, 'trends'=>[1,2,3,4,5,6]];
 $rules = [
  1=>$app(1, $busy),
  2=>$app(2, ['trending'=>9, 'topTrending'=>9] + $busy),
  3=>$app(3, ['Repository'=>'repo/2', 'trending'=>5, 'topTrending'=>5] + $busy),
  4=>$app(4, ['downloads'=>50000, 'topTrending'=>-3] + $busy),
  5=>$app(5, ['trends'=>[1,2]] + $busy),
  6=>$app(6, ['Repository'=>'ich777/steamcmd:x'] + $busy),
  7=>$app(7, ['PluginURL'=>'https://x/seven.plg', 'previousMonthDownloads'=>10] + $busy),
  8=>$app(8, ['PluginURL'=>'https://x/eight.plg', 'previousMonthDownloads'=>90]),
  9=>$app(9, ['PluginURL'=>'https://x/nine.plg', 'previousMonthDownloads'=>0]),
  10=>$app(10, ['Name'=>'Unraid Patch', 'PluginURL'=>'https://x/unraid.patch.plg', 'previousMonthDownloads'=>50]),
  11=>$app(11, ['RecommendedDate'=>100]),
  12=>$app(12, ['RecommendedDate'=>300]),
  13=>$app(13, ['Featured'=>true]),
  14=>$app(14, ['Featured'=>true, 'Blacklist'=>true]),
  15=>$app(15, ['trending'=>1, 'topTrending'=>0.5, 'downloads'=>200000]),
  16=>$app(16, ['FirstSeen'=>1538357653]),
  17=>$app(17, ['FirstSeen'=>1538357652]),
 ];
 $lists = appOfDay($rules)['sections'];
 verify($lists['onlynew'] === [16], 'Recently added: only apps first seen after CA began to record it');
 verify($lists['trending'] === [2,1,15,4], 'Trending: biggest rise first, one app per image, no plugins, steamcmd or short histories, but an app without a history counts');
 verify($lists['topperforming'] === [2,1], 'Top installs: over 100,000 downloads, one app per image');
 verify($lists['topPlugins'] === [8,10,7], 'Top plugins: most downloads last month first, none without downloads');
 verify($lists['spotlight'] === [12,11], 'Spotlight: newest recommendation first');
 verify($lists['featured'] === [13,14], 'Featured keeps the feed order');
 $GLOBALS['caSettings']['featuredDisable'] = 'no';
 verify(homeSectionInstalledFilter('topPlugins', $lists['topPlugins'], $rules) === [8,7], 'Unraid Patch is left out while Featured is shown');
 $GLOBALS['caSettings']['featuredDisable'] = 'yes';
 verify(homeSectionInstalledFilter('topPlugins', $lists['topPlugins'], $rules) === [8,10,7], 'Unraid Patch is listed when Featured is hidden and it is not installed');
 foreach (['repo/13', 'repo/13:latest'] as $image) {
  $GLOBALS['containers'] = [['Image'=>$image]];
  verify(homeSectionInstalledFilter('featured', $lists['featured'], $rules) === [14], "Featured leaves out an installed container: $image");
 }
 $GLOBALS['containers'] = [];
 verify(homeSectionInstalledFilter('featured', $lists['featured'], $rules) === [13,14], 'Featured shows a container again once it is removed');
 $plugin = [1=>$app(1, ['Featured'=>true, 'PluginURL'=>'https://x/one.plg'])];
 touch("$tmp/installed-one.plg");
 foreach ([[false, false, []], [true, false, [1]], [false, true, [1]]] as [$update, $uninstallOnly, $expected]) {
  $plugin[1]['UninstallOnly'] = $uninstallOnly;
  verify(homeSectionInstalledFilter('featured', [1], $plugin) === $expected, 'Installed Featured plugin, '.($update ? 'with an update' : ($uninstallOnly ? 'that can only be uninstalled' : 'up to date')).': '.($expected ? 'shown' : 'left out'));
 }
 touch("$tmp/installed-unraid.patch.plg");
 verify(homeSectionInstalledFilter('topPlugins', $lists['topPlugins'], $rules) === [8,7], 'Unraid Patch is left out once it is installed');

 // The Home page itself.
 $big = $rules;
 for ($i=18; $i<=220; $i++) $big[$i] = $app($i, []);
 $GLOBALS['templatesVersion'] = 'home';
 $GLOBALS['caSettings']['featuredDisable'] = 'no';
 verify(GetContentHelpers::handleHomeStartupDisplay($big) === true, 'Home is shown');
 preg_match("/data-home-section='topPlugins' data-home-generation='(\w+)' data-home-offset='2' data-home-total='2'>\[8,7\]</", $GLOBALS['response']['display'], $row);
 verify($row, 'The Home row leaves out Unraid Patch');
 $GLOBALS['templates'] = $big;
 $_POST = ['section'=>'topPlugins', 'generation'=>$row[1] ?? '', 'offset'=>1];
 display_home_section();
 verify($GLOBALS['response'] === ['display'=>'[7]', 'offset'=>2, 'total'=>2], 'Scrolling continues the row Home made');
 $GLOBALS['templatesVersion'] = 'next feed';
 display_home_section();
 verify($GLOBALS['response'] === ['stale'=>true], 'Scrolling a row from another feed is refused, even if its lists are still saved');

 $sections = array_column(caHomeSections(), null, 'type');
 verify($sections['random']['cat'] === 'homeRandom', 'Random Show More has a dedicated category');
 verify(GetContentHelpers::resolveCategoryContext('homeRandom')['action'] === 'homeRandom', 'Random category routes to saved IDs');
 $savedOrder = [9,3,7,1,8,2,6,4,5,10,11,12,13,14,15,16,17,18];
 $GLOBALS['templatesVersion'] = 'feed3';
 saveLists(['random'=>$savedOrder]);
 $more = GetContentHelpers::randomHomeTemplates($file);
 verify(array_column($more, 'ID') === $savedOrder, 'Show More uses the saved Home order');
 verify(array_column(array_slice($more,6,6), 'ID') === array_slice($savedOrder,6,6), 'Following pages keep the Home sequence');
 $withoutTail = $file; unset($withoutTail[18]); $withoutTail[17]['Deprecated'] = true;
 verify(array_column(GetContentHelpers::randomHomeTemplates($withoutTail),'ID') === array_slice($savedOrder,0,-2), 'Unavailable apps are removed without sorting survivors');
 $GLOBALS['caSettings']['startup'] = 'onlynew';
 GetContentHelpers::randomHomeTemplates($file);
 verify($GLOBALS['caSettings']['startup'] === 'onlynew', 'Random submenu preserves startup settings');
 $GLOBALS['templates'] = $file;
 saveLists(['onlynew'=>array_slice($ids,0,17), 'topPlugins'=>[8,10,7]]);
 $all = [];
 foreach ([0,6,12] as $offset) {
  $_POST = ['section'=>'onlynew','generation'=>$generation,'offset'=>$offset];
  display_home_section();
  $result = $GLOBALS['response'];
  $all = array_merge($all,json_decode($result['display'],true));
  verify($result['offset'] === min($offset+6,17), 'Bounded cursor advances through final partial batch');
 }
 verify($all === array_slice($ids,0,17), 'Paging uses saved ordering without repeats or omissions');
 $_POST = ['section'=>'onlynew','generation'=>$generation,'offset'=>2,'limit'=>999];
 display_home_section();
 verify(count(json_decode($GLOBALS['response']['display'],true)) === 12, 'Server caps virtual windows at twelve');
 verify($GLOBALS['response']['offset'] === 14, 'Window supports arbitrary cached ID offsets');
 unset($_POST['limit']); $_POST['offset'] = 12;
 $_POST['generation'] = 'old'; display_home_section();
 verify($GLOBALS['response'] === ['stale'=>true], 'Reject previous Home generation');
 $_POST['generation'] = $generation; unset($GLOBALS['templates'][6]); display_home_section();
 verify($GLOBALS['response'] === ['stale'=>true], 'Reject IDs removed from feed');
 $GLOBALS['templates'] = $rules; $GLOBALS['caSettings']['featuredDisable'] = 'no';
 $_POST = ['section'=>'topPlugins','generation'=>$generation,'offset'=>0];
 display_home_section();
 verify($GLOBALS['response']['display'] === '[8,7]' && $GLOBALS['response']['total'] === 2, 'Scrolling leaves out the same apps as the Home row');
 echo "Home section assertions passed\n";
} finally {
 foreach (glob("$tmp/*") as $path) unlink($path);
 rmdir($tmp);
}
