<?php
/* Print the real markup of cards and sidebar badge rows, for the layout checks in test_card_corner.cjs. */
require_once dirname(__DIR__).'/load_functions.php';
$skin = dirname(__DIR__, 2).'/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow';
$caSettings = [];
function tr($text) { return $text; }
function validURL($url) { return false; }
function caIsPublicHttpUrl($url) { return false; }
function startsWith($text, $start) { return strpos($text, $start) === 0; }
function caIsDockerRunning() { return true; }
function caProtectDescriptionAngles($text) { return $text; }
function markdown($text) { return $text; }
caTestLoadFunctions('include/helpers.php', ['caHtml', 'caPinKey']);
require_once "$skin/skin_helpers.php";
caTestLoadFunctions('skins/Narrow/skin.php', ['displayCard']);

$app = ['Name'=>'netdata', 'SortName'=>'netdata', 'Repository'=>'netdata/netdata', 'RepoName'=>'Roland', 'Overview'=>'Text', 'Description'=>'Text', 'Icon'=>'', 'RecommendedDate'=>1614600000];
$two = $app + ['UpdateAvailable'=>true, 'Installed'=>true, 'Running'=>true, 'Pinned'=>true, 'ca_fav'=>true];
echo json_encode([
	'cards' => [
		'no badges' => displayCard($app),
		'two rows' => displayCard($two),
		'four rows' => displayCard($two + ['Official'=>true, 'Deprecated'=>true, 'Compatible'=>false, 'Beta'=>true]),
	],
	'ticks' => [
		'app' => displayCard($app + ['Removable'=>true]),
		'repository' => displayCard($app + ['RepositoryTemplate'=>true]),
	],
	'sidebars' => ['hidden' => caBuildSidebarFlag($app), 'shown' => caBuildSidebarFlag($app + ['Pinned'=>true])],
]);
