<?php
/* The exact search suggestion list, and mySort's order when a sort key is missing. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
caTestLoadFunctions('include/helpers.php', ['mySort','addMissingVars','startsWith']);
require_once dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/populate_autocomplete_helpers.php';

$warnings = [];
set_error_handler(function($level, $message) use (&$warnings) { $warnings[] = $message; return true; });

$GLOBALS['caSettings'] = ['hideDeprecated'=>'true', 'hideIncompatible'=>'true'];
$templates = [
	['Language'=>'French', 'LanguageLocal'=>'Francais', 'Repo'=>'Language Repo', 'Compatible'=>true],
	['Repo'=>"Alice's Repository", 'SortName'=>'CA Backup', 'Author'=>'Alice', 'Compatible'=>true],
	['Repo'=>'Bob Repo', 'SortName'=>'Plex', 'Author'=>'Bob', 'ExtraSearchTerms'=>'Media%20Server TV', 'Compatible'=>true],
	['Repo'=>'Hidden Repo', 'SortName'=>'Blacklisted App', 'Author'=>'Mallory', 'Blacklist'=>true, 'Compatible'=>true],
];
$seed = ['Tools', "carol's repository"=>"Carol's Repository"];
$templates[] = ['SortName'=>'Editor', 'Author'=>'Carol', 'Compatible'=>true];
$before = $seed;
$list = PopulateAutoCompleteHelpers::finalizeSuggestions(PopulateAutoCompleteHelpers::addTemplateSuggestions($templates, $seed));
eq('every helper adds its suggestions, in order', [
	'Tools', "Carol's Repository", 'French', 'Francais', "Alice's Repository", 'ca backup', 'backup', 'Alice',
	'Bob Repo', 'plex', 'Bob', 'media server', 'tv', 'editor',
], $list);
eq('the list passed in is not changed', $before, $seed);

$apps = [
	['ID'=>'absent'],
	['ID'=>'low', 'trendDelta'=>-1.5],
	['ID'=>'null', 'trendDelta'=>null],
	['ID'=>'high', 'trendDelta'=>12],
	['ID'=>'mid', 'trendDelta'=>2],
];
foreach (['Down'=>['high','mid','low','absent','null'], 'Up'=>['absent','null','low','mid','high']] as $direction => $expected) {
	$GLOBALS['sortOrder'] = ['sortBy'=>'trendDelta', 'sortDir'=>$direction];
	$sorted = $apps;
	mySort($sorted);
	eq("trendDelta $direction with missing values", $expected, array_column($sorted, 'ID'));
}
$GLOBALS['sortOrder'] = ['sortBy'=>'Name', 'sortDir'=>'Up'];
$named = [['SortName'=>'beta'], ['SortName'=>'Alpha'], ['SortName'=>'Gamma']];
mySort($named);
eq('Name ignores case', ['Alpha','beta','Gamma'], array_column($named, 'SortName'));

/* The order must stay what the old usort() callback gave, for every kind of value. */
function oldCompare($a, $b) {
	$by = $GLOBALS['sortOrder']['sortBy'];
	$number = in_array($by, ['downloads','trendDelta','trending','previousMonthDownloads','totalDownloads'], true);
	$c = $number ? ($a[$by] ?? "") : strtolower($a[$by] ?? "");
	$d = $number ? ($b[$by] ?? "") : strtolower($b[$by] ?? "");
	if (!is_numeric($c)) {
		$c = strtolower($c);
		$d = strtolower($d);
	}
	$result = $c > $d ? 1 : ($c < $d ? -1 : 0);
	return $GLOBALS['sortOrder']['sortDir'] == 'Down' ? -$result : $result;
}
$values = [null, "", "10", "9", "9a", "1e1", "Plex", "plex", "PLEX 2", " space", "Ärger", 0, 5, -1.5, 12.0, 100, "100", true, false, "0"];
mt_srand(7);
$mixed = [];
for ($i = 0; $i < 400; $i++) {
	$value = $values[mt_rand(0, count($values) - 1)];
	/* Trends are never true or false, and the old callback contradicted itself on those. */
	$trend = is_bool($value) ? null : $value;
	$mixed["key$i"] = ['ID'=>$i] + (mt_rand(0, 9) ? ['SortName'=>$value, 'trending'=>$trend] : []);
}
foreach (['SortName','trending'] as $by) foreach (['Up','Down'] as $direction) {
	$GLOBALS['sortOrder'] = ['sortBy'=>$by, 'sortDir'=>$direction];
	$old = $new = $mixed;
	usort($old, 'oldCompare');
	mySort($new);
	eq("$by $direction keeps the old order, with ties", array_column($old, 'ID'), array_column($new, 'ID'));
	eq("$by $direction renumbers the list", true, array_is_list($new));
}
$GLOBALS['sortOrder'] = null;
$none = [];
$one = ['only'=>['ID'=>1]];
mySort($none);
mySort($one);
eq('lists too short to sort need no sort order', [[], [['ID'=>1]]], [$none, $one]);

eq('no PHP warnings', [], $warnings);
suite_done();
