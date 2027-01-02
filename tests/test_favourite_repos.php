<?php
/* The favourite repositories: one name per line in a plain text file. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
$plugin = dirname(__DIR__)."/source/community.applications/usr/local/emhttp/plugins/community.applications";
$folder = sys_get_temp_dir().'/ca-favourites-'.bin2hex(random_bytes(4));
mkdir($folder);
register_shutdown_function(function() use ($folder) {
	array_map('unlink', glob("$folder/*"));
	rmdir($folder);
});
$keys = ['favouriteRepos','repositoryList','repositoriesDisplayed','startupDisplayed','dockerSearchActive','community-templates-displayed','community-templates-allSearchResults','community-templates-catSearchResults','pluginSettings','pinnedV2','warningAccepted','caAdmin','jsonFormat','ignoredRepos','keptImages'];
define('CA_PATHS', array_combine($keys, array_map(fn($key) => "$folder/$key", $keys)) + ['tempFiles'=>"$folder/cache/tempFiles"]);
function readJsonFile($file) { return is_file($file) ? json_decode(file_get_contents($file), true) : []; }
function writeJsonFile($file, $value) { return file_put_contents($file, json_encode($value)); }
function postReturn($value) { $GLOBALS['response'] = $value; }
function debug($message) {}
function tr($text) { return $text; }
function addMissingVars($template) { return $template + ['bio'=>null]; }
function caStartupDisplayed() { return false; }
function caUninstallCheckbox($template) { return false; }
caTestLoadFunctions('include/helpers.php', ['caFavouriteRepos','ca_file_put_contents','caJsArg','getPost','getPostArray','mySort','caHtml','searchText']);
caTestLoadFunctions('include/exec.php', ['changeFavourites','getFavourites','displayRepositories','caSortRepositories','caSortDisplayedRepositories','saveSettings']);
caTestLoadFunctions('skins/Narrow/skin_helpers.php', ['caRenderCheckbox']);
preg_match('/^function favouriteApps\(.*?^\}/ms', file_get_contents("$plugin/include/exec.php"), $source);
eval(str_replace('__DIR__', var_export("$plugin/include", true), $source[0]));

$file = CA_PATHS['favouriteRepos'];
function change(array $post): array { $_POST = $post; changeFavourites(); return $GLOBALS['response']; }

echo "The file\n";
eq('without a file there are no favourites', [], caFavouriteRepos());
eq('the first favourite is saved', ['saved'=>true, 'favourites'=>["binhex's Repository"]], change(['add'=>["binhex's Repository"]]));
change(['add'=>['linuxserver.io', 'Café "Quoted" \\ * Repository', '123']]);
eq('each name is one line that ends with CR/LF', "binhex's Repository\r\nlinuxserver.io\r\nCafé \"Quoted\" \\ * Repository\r\n123\r\n", file_get_contents($file));
eq('the names are read back as they are', ["binhex's Repository", 'linuxserver.io', 'Café "Quoted" \\ * Repository', '123'], caFavouriteRepos());
getFavourites();
eq('and sent to the page', ['favourites'=>caFavouriteRepos()], $response);
eq('one request adds and removes, and leaves the others alone', ["binhex's Repository", '123', 'New'], change(['add'=>['New'], 'remove'=>['linuxserver.io', 'Café "Quoted" \\ * Repository', 'Never added']])['favourites']);
eq('a favourite is never in the file twice', ["binhex's Repository", '123', 'New'], change(['add'=>['New', '123']])['favourites']);
$before = file_get_contents($file);
foreach (["Bad\r\nOther", "Bad\nOther", "Bad\0", '', ' ', ['array']] as $bad) {
	ok('a name that is not one line is refused: '.json_encode($bad), isset(change(['add'=>['Good', $bad]])['error']) && file_get_contents($file) === $before);
}
chmod($file, 0);
if ( @file_get_contents($file) === false ) {
	eq('nothing is saved when the file can not be read', ['saved'=>false], change(['add'=>['Another']]));
}
chmod($file, 0644);
eq('so the favourites are still there', $before, file_get_contents($file));
eq('the last favourite can be removed', [], change(['remove'=>["binhex's Repository", '123', 'New']])['favourites']);
file_put_contents($file, "One\nTwo\r\n\r\n  \r\nTwo\r\nThree");
eq('a file that was edited by hand can have other line ends and empty lines', ['One','Two','Three'], caFavouriteRepos());
file_put_contents($file, "\xEF\xBB\xBFOne\r\nCaf\xE9 Repository\r\nCafé\r\n");
eq('a byte order mark and a line that is not UTF-8 are left out', ['One','Café'], caFavouriteRepos());
eq('and the first favourite of that file can be removed', ['Café'], change(['remove'=>['One']])['favourites']);

echo "The lists\n";
$caSettings = ['hideDeprecated'=>'true', 'hideIncompatible'=>'true'];
$sortOrder = ['sortBy'=>'Name', 'sortDir'=>'Up'];
$templates = [];
foreach ([['Zulu','Fav One',[]], ['Alpha','Fav Two',[]], ['Mike','Other',[]], ['Old','Fav One',['Deprecated'=>true]], ['Gone','Fav One',['Blacklist'=>true]], ['Hidden','Fav Two',['Displayable'=>false]], ['Bio','With Bio',[]]] as [$name, $repository, $extra])
	$templates[] = $extra + ['Name'=>$name, 'SortName'=>$name, 'RepoName'=>$repository, 'Blacklist'=>false, 'Deprecated'=>false, 'Compatible'=>true, 'Displayable'=>true, 'Private'=>false, 'Plugin'=>false];
writeJsonFile(CA_PATHS['repositoryList'], ['Fav One'=>['icon'=>'x'], 'Fav Two'=>['icon'=>'x','bio'=>'Hi'], 'Other'=>['icon'=>'x'], 'With Bio'=>['icon'=>'x','bio'=>'Hi']]);
file_put_contents($file, "Fav Two\r\nFav One\r\nNot in the feed\r\n");
$names = fn($key, $field) => array_column(readJsonFile(CA_PATHS[$key])['community'], $field);
writeJsonFile(CA_PATHS['community-templates-displayed'], ['community'=>$templates]);
displayRepositories();
eq('the favourites are the first repositories, then those with a bio', ['Fav One','Fav Two','With Bio','Other'], $names('repositoriesDisplayed', 'RepoName'));
change(['add'=>['Other'], 'remove'=>['Fav One']]);
eq('the sidebar button leaves the order as the page has it', ['Fav One','Fav Two','With Bio','Other'], $names('repositoriesDisplayed', 'RepoName'));
change(['add'=>['With Bio'], 'remove'=>['Fav Two'], 'sort'=>'true']);
eq('the button at the bottom sorts the repositories on screen again', ['Other','With Bio','Fav Two','Fav One'], $names('repositoriesDisplayed', 'RepoName'));
change(['add'=>['Fav One','Fav Two'], 'remove'=>['Other','With Bio']]);
touch(CA_PATHS['community-templates-allSearchResults']);
favouriteApps();
eq('Favourite Repo shows the apps of every favourite, without hidden ones', ['Alpha','Zulu'], $names('community-templates-displayed', 'Name'));
eq('the menu item stays enabled', '', $response['script']);
ok('the last search and repository list are forgotten', ! is_file(CA_PATHS['community-templates-allSearchResults']) && ! is_file(CA_PATHS['repositoriesDisplayed']));
displayRepositories();
eq('Repositories then shows only the favourites', ['Fav One','Fav Two'], $names('repositoriesDisplayed', 'RepoName'));

unlink(CA_PATHS['repositoriesDisplayed']);
change(['add'=>['Other'], 'sort'=>'true']);
ok('without repositories on screen there is nothing to sort', ! is_file(CA_PATHS['repositoriesDisplayed']));

echo "The checkbox\n";
$box = fn($favourite) => caRenderCheckbox(['RepositoryTemplate'=>true, 'RepoName'=>"Bob's <b>", 'ca_fav'=>$favourite], '', 'Bob', '');
ok('a repository card has a checkbox with its full name', str_contains($box(true), "class='ca_favouriteCheck'") && str_contains($box(true), "data-repository='".caHtml("Bob's <b>")."'"));
ok('it is ticked for a favourite', str_contains($box(true), ' checked>'));
ok('and not for another repository', ! str_contains($box(false), 'checked>'));
eq('an app card does not get it', '', caRenderCheckbox(['RepoName'=>'Bob', 'ca_fav'=>true], '', 'Bob', ''));

file_put_contents($file, "Not in the feed\r\n");
favouriteApps();
ok('Favourite Repo is disabled when no favourite has apps', str_contains($response['script'], "$('.favouriteRepo').addClass('caMenuDisabled')"));

echo "Delete all setting files\n";
file_put_contents($file, "One\r\n");
$_POST = ['caFactoryReset'=>'1'];
saveSettings();
ok('the favourites are deleted too', ! is_file($file) && caFavouriteRepos() === []);

suite_done();
