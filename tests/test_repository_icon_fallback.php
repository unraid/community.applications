<?php
/* Repository profiles use the CA glyph when their icon is missing or unsafe. */
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/load_functions.php';

const CA_PATHS = ['repositoryList' => 'test-repositories'];

function caIsPublicHttpUrl(string $url): bool {
	return $url === 'https://example.com/repo.png';
}
function readJsonFile($path) { return $GLOBALS['repoFixtures']; }
function markdown($text) { return $text; }
function caSummarizeRepositoryTemplates($templates, $repository) { return []; }
function caBuildRepoDonationSection($repo) { return ''; }
function caBuildRepoMediaSection($repo, $iconUrl = '') { return ''; }
function caBuildRepoLinkSection($repo) { return ''; }
function caBuildRepoStatsSection($repo, $totals) { return ''; }
function caIsAdmin() { return false; }
function validURL($url) { return true; }

function tr($text) { return $text; }
function caFavouriteRepos(): array { return $GLOBALS['favourites'] ?? []; }

caTestLoadFunctions('include/helpers.php', ['caHtml']);
caTestLoadFunctions('skins/Narrow/skin_helpers.php', ['caBuildIconMarkup', 'caBuildSidebarFlag', 'caStackBadges', 'caCollectBadges', 'caFavouriteBadge']);
caTestLoadFunctions('skins/Narrow/skin.php', ['getRepoDescriptionSkin']);

$GLOBALS['templates'] = [];
$GLOBALS['caSettings'] = ['dev' => 'no'];

foreach ([
	'missing' => [],
	'unsafe' => ['icon' => 'http://127.0.0.1/admin'],
	'public' => ['icon' => 'https://example.com/repo.png'],
] as $case => $repo) {
	$GLOBALS['repoFixtures'] = ['Example' => $repo];
	$card = caBuildIconMarkup(['RepositoryTemplate' => true, 'Icon' => $repo['icon'] ?? ''], false);
	$popup = getRepoDescriptionSkin('Example')['description'];
	if ($case === 'public') {
		ok('public repo card keeps image', str_contains($card, "src='https://example.com/repo.png'"));
		ok('public repo popup keeps gallery trigger', str_contains($popup, "class='popupIcon caIconOpensGallery' src='https://example.com/repo.png'"));
	} else {
		ok("$case repo card uses CA glyph", str_contains($card, "class='caLogoIcon displayIcon'"));
		ok("$case repo popup uses CA glyph", str_contains($popup, "class='popupIcon caLogoIcon'"));
		ok("$case repo does not use question image", !str_contains($card . $popup, 'question.png'));
	}
}

$shown = "data-repository='Example' style=''";
ok('the profile of another repository hides the Favourite badge', ! str_contains(getRepoDescriptionSkin('Example')['description'], $shown));
$GLOBALS['favourites'] = ['Other', 'Example'];
ok('the profile of a favourite repository shows the Favourite badge', str_contains(getRepoDescriptionSkin('Example')['description'], $shown));

$app = caBuildIconMarkup(['Icon' => ''], false);
ok('ordinary app keeps question image fallback', str_contains($app, 'question.png'));
ok('ordinary app does not use CA glyph', !str_contains($app, 'caLogoIcon'));

suite_done();
