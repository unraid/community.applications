<?php
/* Exercise both renderer entry points through moderation, then capture the
   template before appliance-specific Docker/UI work. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
$sentinel = tempnam(sys_get_temp_dir(), 'ca-skin-');
define('CA_PATHS', array_fill_keys([
	'community-templates-info', 'community-templates-allSearchResults',
	'community-templates-displayed', 'warningAccepted',
], $sentinel) + ['repositoryList'=>'repos', 'extraBlacklist'=>'blacklist', 'extraDeprecated'=>'deprecated', 'pinnedV2'=>'pins']);
class CapturedTemplate extends Exception {
	public function __construct(public array $template) { parent::__construct('captured'); }
}
function readJsonFile($path, $default = []) {
	if ($path === 'deprecated') return ['example/chat:latest'=>'Global deprecated comment'];
	if ($path === 'blacklist') return ['example/chat:latest'=>'Global blacklist comment'];
	return [];
}
function caDockerContext() { return ['info'=>[], 'dockerUpdateStatus'=>[]]; }
function caNormalizeSelectedApps($value) { return [[], []]; }
function caProcessDockerTemplate($template, $info, $updates) { throw new CapturedTemplate($template); }
function caInitializeDockerState($client) { return [[], [], []]; }
function caLocateTemplate($displayed, $path) { return [$GLOBALS['currentTemplate'], 0]; }
function caPrepareLanguagePack($template, &$language) { throw new CapturedTemplate($template); }
caTestLoadFunctions('include/helpers.php', ['addMissingVars', 'caPinKey', 'caPinnedApps']);
caTestLoadFunctions('skins/Narrow/skin_helpers.php', ['caSliceDisplayedTemplates', 'caCollectBadges']);
// Load the old helper when running this regression test at the base commit.
$helperSource = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin_helpers.php');
if (strpos($helperSource, 'function caApplyModerationOverrides(') !== false) {
	caTestLoadFunctions('skins/Narrow/skin_helpers.php', ['caApplyModerationOverrides']);
}
caTestLoadFunctions('skins/Narrow/skin.php', ['my_display_apps', 'getPopupDescriptionSkin']);
function caFavouriteRepos(): array { return $GLOBALS['favourites'] ?? []; }
$GLOBALS['caSettings'] = ['NoInstalls'=>false, 'maxPerPage'=>24];
try {
	foreach ([false, true] as $deprecated) {
		$template = ['Name'=>'Chat', 'RepoName'=>'Example', 'Repository'=>'example/chat:latest',
			'Path'=>'/templates/chat'.($deprecated ? '-1' : '').'.xml',
			'Deprecated'=>$deprecated, 'Blacklist'=>false, 'ModeratorComment'=>'Template comment'];
		$GLOBALS['templates'] = [$template];
		$GLOBALS['currentTemplate'] = $template;
		foreach (['cards', 'popup'] as $surface) {
			try {
				if ($surface === 'cards') my_display_apps([$template]);
				else getPopupDescriptionSkin($template['Path']);
				throw new RuntimeException('Capture point was not reached');
			} catch (CapturedTemplate $capture) {
				eq("$surface preserves per-template deprecation", $deprecated, $capture->template['Deprecated']);
				eq("$surface preserves per-template blacklist", false, $capture->template['Blacklist']);
				eq("$surface preserves template comment", 'Template comment', $capture->template['ModeratorComment']);
				$badges = implode('', caCollectBadges($capture->template));
				eq("$surface shows deprecated badge only for deprecated template", $deprecated, str_contains($badges, '>Deprecated<'));
			}
		}
	}
} finally {
	unlink($sentinel);
}
suite_done();
