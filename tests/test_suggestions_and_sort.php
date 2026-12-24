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
	usort($sorted, 'mySort');
	eq("trendDelta $direction with missing values", $expected, array_column($sorted, 'ID'));
}
$GLOBALS['sortOrder'] = ['sortBy'=>'Name', 'sortDir'=>'Up'];
$named = [['SortName'=>'beta'], ['SortName'=>'Alpha'], ['SortName'=>'Gamma']];
usort($named, 'mySort');
eq('Name ignores case', ['Alpha','beta','Gamma'], array_column($named, 'SortName'));
eq('no PHP warnings', [], $warnings);
suite_done();
