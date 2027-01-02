<?php
/* mySort() sorts the list it is given. Passed to usort() as a callback it would only warn and leave the list unsorted. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
$plugin = dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications';

$callbacks = [];
$scanned = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($plugin, FilesystemIterator::SKIP_DOTS)) as $file) {
	if (!in_array($file->getExtension(), ['php','page','html'], true)) continue;
	$scanned++;
	if (preg_match('/["\']mySort["\']/i', file_get_contents($file->getPathname()))) $callbacks[] = $file->getFilename();
}
eq('no file passes mySort as a callback', [], $callbacks);
eq('the plugin files were searched', true, $scanned > 10);

/* A new sort order sorts every list CA has saved. */
$keys = ['sortOrder','pinnedV2','community-templates-displayed','community-templates-allSearchResults','community-templates-catSearchResults','repositoriesDisplayed'];
$folder = sys_get_temp_dir().'/ca-sort-'.getmypid();
mkdir($folder);
define('CA_PATHS', array_combine($keys, array_map(fn($key) => "$folder/$key", $keys)));
function readJsonFile($file, $default = []) { return is_file($file) ? json_decode(file_get_contents($file), true) : $default; }
function writeJsonFile($file, $value) { return file_put_contents($file, json_encode($value)); }
function postReturn($value) { $GLOBALS['response'] = $value; }
function getPostArray($name) { return $_POST[$name]; }
function caFavouriteRepos(): array { return $GLOBALS['favourites'] ?? []; }
caTestLoadFunctions('include/exec.php', ['caSortRepositories','caSortDisplayedRepositories']);
caTestLoadFunctions('include/helpers.php', ['mySort','caPinKey','caPinnedApps']);
preg_match('/^function changeSortOrder\(.*?^\}/ms', file_get_contents("$plugin/include/exec.php"), $source);
eval(str_replace('__DIR__', var_export("$plugin/include", true), $source[0]));

$apps = array_map(fn($name) => ['SortName'=>$name], ['delta','Alpha','charlie','Bravo']);
$repositories = [['SortName'=>'e','RepoName'=>'e'], ['SortName'=>'d'], ['SortName'=>'c','bio'=>'x'], ['SortName'=>'b'], ['SortName'=>'a','bio'=>'x']];
foreach ($repositories as &$repository) $repository += ['bio'=>null];
unset($repository);
$favourites = ['e'];
foreach (['Up'=>['Alpha','Bravo','charlie','delta'], 'Down'=>['delta','charlie','Bravo','Alpha']] as $direction => $expected) {
	writeJsonFile(CA_PATHS['community-templates-displayed'], ['community'=>$apps]);
	writeJsonFile(CA_PATHS['community-templates-catSearchResults'], ['community'=>$apps]);
	writeJsonFile(CA_PATHS['community-templates-allSearchResults'], ['community'=>$apps, 'filter'=>'a', 'searchSections'=>[['name'=>'officialHit','size'=>2], ['name'=>'anyHit','size'=>2]]]);
	writeJsonFile(CA_PATHS['repositoriesDisplayed'], ['community'=>$repositories]);
	$_POST['sortOrder'] = ['sortBy'=>'Name', 'sortDir'=>$direction];
	changeSortOrder();
	$names = fn($key) => array_column(readJsonFile(CA_PATHS[$key])['community'], 'SortName');
	eq("$direction: the apps on screen", $expected, $names('community-templates-displayed'));
	eq("$direction: search results in a category", $expected, $names('community-templates-catSearchResults'));
	eq("$direction: each section of the search results", $direction == 'Up' ? ['Alpha','delta','Bravo','charlie'] : ['delta','Alpha','charlie','Bravo'], $names('community-templates-allSearchResults'));
	eq("$direction: favourite repositories stay first, then those with a bio", $direction == 'Up' ? ['e','a','c','b','d'] : ['e','c','a','d','b'], $names('repositoriesDisplayed'));
}
eq('the page is told it worked', ['status'=>'ok'], $response);
array_map('unlink', glob("$folder/*"));
rmdir($folder);
suite_done();
