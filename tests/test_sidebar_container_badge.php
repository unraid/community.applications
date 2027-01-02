<?php
/* Drive the real sidebar renderer up to the badge state, with the live Docker
   list and the cached container info supplied separately. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
$sentinel = tempnam(sys_get_temp_dir(), 'ca-badge-');
define('CA_PATHS', array_fill_keys([
	'community-templates-info', 'community-templates-allSearchResults',
	'community-templates-displayed', 'warningAccepted',
], $sentinel) + ['repositoryList'=>'repos', 'extraBlacklist'=>'blacklist', 'extraDeprecated'=>'deprecated', 'pinnedV2'=>'pins']);
class CapturedTemplate extends Exception {
	public function __construct(public array $template) { parent::__construct('captured'); }
}
function tr($text) { return $text; }
function caFavouriteRepos(): array { return $GLOBALS['favourites'] ?? []; }
function readJsonFile($path, $default = []) { return $path === 'pins' ? $GLOBALS['pins'] : []; }
$pins = [];
function searchArray($array, $key, $value) {
	foreach ($array as $index => $row) if (($row[$key] ?? null) === $value) return $index;
	return false;
}
function caInitializeDockerState($client) { return [$GLOBALS['cached'], $GLOBALS['live'], []]; }
function caLocateTemplate($displayed, $path) { return [$GLOBALS['currentTemplate'], 0]; }
function caPrepareLanguagePack($template, &$language) { return ""; }
function caFormatOverview($template) { throw new CapturedTemplate($template); }
caTestLoadFunctions('include/helpers.php', ['addMissingVars', 'caPinKey', 'caPinnedApps']);
caTestLoadFunctions('skins/Narrow/skin_helpers.php', ['caCollectBadges', 'caResolveSelectionState', 'caDockerInstalledName', 'caTemplateContainerRunning']);
$helperSource = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin_helpers.php');
if (strpos($helperSource, 'function caApplyModerationOverrides(') !== false) {
	caTestLoadFunctions('skins/Narrow/skin_helpers.php', ['caApplyModerationOverrides']);
}
caTestLoadFunctions('skins/Narrow/skin.php', ['getPopupDescriptionSkin']);
$GLOBALS['caSettings'] = ['NoInstalls'=>false, 'maxPerPage'=>24];

function sidebarBadges(bool $live, ?bool $cachedRunning): string {
	$container = ['Name'=>'web', 'Image'=>'acme/web:latest'];
	$GLOBALS['live'] = $live ? [$container] : [];
	$GLOBALS['cached'] = $cachedRunning === null ? [] : ['web' => $container + ['running'=>$cachedRunning, 'template'=>'']];
	$GLOBALS['currentTemplate'] = ['Name'=>'web', 'RepoName'=>'Acme', 'Repository'=>'acme/web', 'Path'=>'/templates/web.xml'];
	$GLOBALS['templates'] = [$GLOBALS['currentTemplate']];
	try {
		getPopupDescriptionSkin('/templates/web.xml');
	} catch (CapturedTemplate $capture) {
		return strip_tags(implode('|', caCollectBadges($capture->template)));
	}
	throw new RuntimeException('Capture point was not reached');
}
try {
	eq('running container without a saved template', 'RUNNING', sidebarBadges(true, true));
	eq('stopped container without a saved template', 'STOPPED', sidebarBadges(true, false));
	eq('removed container still in the cache', '', sidebarBadges(false, true));
	eq('container that was never installed', '', sidebarBadges(false, null));

	$flags = function(array $pins, string $favourite): array {
		$GLOBALS['pins'] = $pins;
		$GLOBALS['favourites'] = array_filter(['First', $favourite]);
		$GLOBALS['live'] = $GLOBALS['cached'] = [];
		/* Old values from the saved list must not count. */
		$GLOBALS['currentTemplate'] = ['Name'=>'web', 'SortName'=>'web', 'RepoName'=>'Acme', 'Repository'=>'acme/web', 'Path'=>'/templates/web.xml', 'Pinned'=>! $pins, 'ca_fav'=>$favourite !== 'Acme'];
		try {
			getPopupDescriptionSkin('/templates/web.xml');
		} catch (CapturedTemplate $capture) {
			return [$capture->template['Pinned'], $capture->template['ca_fav']];
		}
		return [];
	};
	eq('the sidebar of a pinned app', [true, false], $flags(['acme/web:latest&web'=>'acme/web:latest&web'], ''));
	eq('the sidebar of an app from a favourite repository', [false, true], $flags([], 'Acme'));
	eq('the sidebar of any other app', [false, false], $flags([], 'Other'));
} finally {
	unlink($sentinel);
}
suite_done();
