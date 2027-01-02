<?
########################################
#                                      #
# Community Applications               #
# Copyright 2020-2026, Lime Technology #
# Copyright 2015-2026, Andrew Zawadzki #
#                                      #
# Licensed under GPL-2.0-or-later      #
# SPDX-License-Identifier:             #
#   GPL-2.0-or-later                   #
#                                      #
########################################

/**
 * HTTP entry point for Community Applications AJAX/actions from the Apps UI.
 *
 * Loads Unraid/Docker integration, routes POST action to handlers (content,
 * installs, pinning, moderation, etc.), and returns HTML/JSON for the frontend.
 */

include_once __DIR__ . "/memory_limit.php";  // REQUIRED LINE
include_once __DIR__ . "/memory_recovery.php";
register_shutdown_function("caRecoverFromOutOfMemory"); // Before the other files, because loading them uses memory too
ini_set('display_errors', 'Off'); // All display errors wind up breaking CA
if (false) {
	// IDE-only hint for static analyzers; never executed at runtime.
	require_once __DIR__ . "/_ide_stubs.php";
}


### Translations section has to be first so that nothing else winds up caching the file(s)

$docroot = $docroot ?? $_SERVER['DOCUMENT_ROOT'] ?: "/usr/local/emhttp";

$_SERVER['REQUEST_URI'] = "docker/apps";

require_once "$docroot/plugins/dynamix/include/Wrappers.php";
require_once "$docroot/plugins/dynamix/include/Translations.php";
require_once "$docroot/plugins/dynamix/include/publish.php";
require_once "$docroot/plugins/dynamix.docker.manager/include/DockerClient.php"; # must be first include due to paths defined
require_once "$docroot/plugins/community.applications/include/paths.php";
require_once "$docroot/plugins/community.applications/include/helpers.php";
require_once "$docroot/plugins/community.applications/include/install_log_helpers.php";
/* skins/Narrow/skin.php (+ skin_helpers.php it pulls in) is ~3300 lines of
   rendering code that only 5 dispatch cases actually need (get_content,
   display_content, getPopupDescription, getRepoDescription, search_dockerhub).
   Lazy-load it inside those cases via caRequireSkin() below instead of paying
   the parse cost on every POST. */
require_once "$docroot/plugins/dynamix.plugin.manager/include/PluginHelpers.php";

/* Safety net for the feed-update lock (CA_PATHS['gettingTemplates']).
   force_update() touch()es it while downloading and unlinks it when done, but a
   fatal (TypeError, OOM, parse error, ...) mid-run skips that cleanup and leaves
   an orphaned marker — which wedges every later force_update on its wait loop.
   This shutdown hook releases the marker when THIS request was holding it
   (force_update sets caOwnsTemplateLock right after the touch) AND the request
   ended on a fatal. The stale-marker guard in force_update is the backstop if
   this ever misses (e.g. an OOM kill that skips shutdown handlers entirely). */
register_shutdown_function(function () {
	if ( empty($GLOBALS['caOwnsTemplateLock']) ) return;
	$err = $GLOBALS['caFatalError'] ?? error_get_last();
	if ( $err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true) ) {
		@unlink(CA_PATHS['gettingTemplates']);
	}
});

/**
 * Lazy-load the Narrow skin (skin.php + skin_helpers.php). Safe to call from
 * any case branch — PHP's require_once dedupes by absolute path. Used by the
 * cases that emit rendered HTML (`get_content`, `display_content`,
 * `getPopupDescription`, `getRepoDescription`, `search_dockerhub`).
 *
 * Pulls in Markdown.php alongside — skin / skin_helpers call markdown() in
 * several spots (overview rendering, repo bio, cards-loop Requires, etc.),
 * so every caRequireSkin consumer also needs the renderer.
 */
function caRequireSkin(): void {
	global $docroot;
	require_once "$docroot/plugins/community.applications/skins/Narrow/skin.php";
	require_once "$docroot/webGui/include/Markdown.php";
}

/**
 * Load the settings, and the templates unless the action never reads them.
 *
 * Reading the templates cache takes most of the time and memory of a small request.
 * List an action only when nothing it calls uses $GLOBALS['templates'] before setting
 * it. force_update reloads the templates itself under the feed lock, and
 * hydrateFullFeed builds its own. tests/test_skip_template_load.php checks the list.
 *
 * @param  string $action POST action
 * @return void
 */
function caLoadGlobals(string $action): void {
	$withoutTemplates = [
		'clearKeptImages',
		'areAppsPinned',
		'changeFavourites',
		'checkModifiedCode',
		'closeMemoryWarning',
		'defaultSortOrder',
		'downloadStatistics',
		'dropInfoCache',
		'force_update',
		'force_update_skip',
		'getCaUpdateTasks',
		'getFavourites',
		'getInstallLogStatus',
		'getOrphanedImages',
		'getSortOrder',
		'hydrateFullFeed',
		'keepOrphanedImage',
		'onStartupScreen',
		'populateAutoComplete',
		'registerTab',
		'removeOrphanedImage',
		'showKeptImages',
	];
	if ( in_array($action, $withoutTemplates, true) ) {
		getSettings();
	} else {
		getGlobals();
	}
}

/* Normalise the action key up front. A missing key (direct GET) or a
   bracketed, array-valued one would otherwise reach htmlspecialchars() in
   the default case and throw a TypeError. Everything below can rely on a
   plain string. */
if ( ! is_scalar($_POST['action'] ?? null) ) {
	$_POST['action'] = "";
}
$_POST['action'] = (string)$_POST['action'];

################################################################################
# Set up any default settings (when not explicitely set by the settings module #
################################################################################

caLoadGlobals($_POST['action']);

// Feed URL selection is resolved at read-time via caFeedPath().

$DockerClient = new DockerClient();
$DockerTemplates = new DockerTemplates();

@mkdir(CA_PATHS['tempFiles'],0777,true);

if ( !is_dir(CA_PATHS['templates-community']) ) {
	@mkdir(CA_PATHS['templates-community'],0777,true);
	@unlink(CA_PATHS['community-templates-info']);
}

debug("POST CALLED ({$_POST['action']})\n".print_r($_POST,true));

$sortOrder = readJsonFile(CA_PATHS['sortOrder']);
if ( ! $sortOrder ) {
	$sortOrder['sortBy'] = "Name";
	$sortOrder['sortDir'] = "Up";
	writeJsonFile(CA_PATHS['sortOrder'],$sortOrder);
}

############################################
##                                        ##
## BEGIN MAIN ROUTINES CALLED BY THE HTML ##
##                                        ##
############################################
$GLOBALS['action'] = $_POST['action'] ?? "Unknown";

/* Cross-tab feed-update detection. JS sets caFeedCheck=true on every
   request from a tab that has previously called `registerTab` (which
   creates a per-tab marker file at CA_PATHS['registeredTabs']/{tabId}).
   If the marker is now missing, another tab has triggered a feed
   download (which wipes the entire tempFiles directory, including the
   registered-tabs subfolder) and this tab is operating on stale state —
   short-circuit the action and tell JS to throw up the reload banner.
   Cheap is_file check on every request, no nchan, no buffered-message
   race. The tab that initiated the download re-registers itself inside
   DownloadApplicationFeed before returning, so the driving tab stays
   in sync. */
if ( ! empty($_POST['caFeedCheck']) && ! in_array($_POST['action'],['verifyMultiInstall','clearMultiPluginPending'],true) ) {
	$_caTabIdForCheck = (string)($_POST['tabId'] ?? '');
	if ($_caTabIdForCheck === '' || ! file_exists(CA_PATHS['registeredTabs'] . '/' . basename($_caTabIdForCheck))) {
		postReturn(['feedUpdated' => true]);
		return;
	}
}

switch ($_POST['action']) {
	case 'verifyMultiInstall':
		verifyMultiInstall();
		break;
	case 'getCaUpdateTasks':
		$ids = [];
		if (is_file('/usr/local/emhttp/plugins/dynamix/include/TaskCommand.php')) {
			foreach (glob(CA_PATHS['tasks'].'/*.json') ?: [] as $file) {
				$task = json_decode(@file_get_contents($file), true);
				if (!is_array($task) || ($task['cmd'] ?? '') !== 'plugin update community.applications.plg') continue;
				$id = $task['id'] ?? null;
				// Match the task endpoint's ID rules and the file we actually inspected.
				if (is_string($id) && preg_match('/^[a-f0-9]+$/', $id) && basename($file, '.json') === $id) {
					$ids[] = $id;
				}
			}
		}
		postReturn(['status' => 'ok', 'ids' => $ids]);
		break;
	case 'getInstallLogStatus':
		postReturn(['exists' => (bool)caInstallLogTasks()]);
		break;
	case 'registerTab':
		/* Bootstrap-time tab registration. JS calls this once after the
		   tab finishes its initial load and before arming the feedCheck
		   flag. Creates the marker file the pre-switch guard checks.
		   Reports back whether the marker is actually on disk so the
		   client only arms its caFeedCheck flag against a real
		   registration — ensureTabRegistered rejects malformed tabIds
		   and mkdir/touch failures otherwise. */
		postReturn(['status' => ensureTabRegistered() ? 'ok' : 'failed']);
		break;
	case 'get_content':
		caRequireSkin();
		get_content();
		break;
	case 'hydrateFullFeed':
		hydrateFullFeed();
		break;
	case 'force_update':
		force_update();
		break;
	case 'force_update_skip':
		force_update_skip();
		break;
	case 'home_section':
		caRequireSkin();
		display_home_section();
		break;
	case 'display_content':
		caRequireSkin();
		display_content();
		break;
	case 'dismiss_warning':
		dismiss_warning();
		break;
	case 'closeMemoryWarning':
		closeMemoryWarning();
		break;
	case 'previous_apps':
		previous_apps();
		break;
	case 'installedAndPreviousCounts':
		installedAndPreviousCounts();
		break;
	case 'remove_application':
		remove_application();
		break;
	case 'updatePLGstatus':
		updatePLGstatus();
		break;
	case 'uninstall_docker':
		uninstall_docker();
		break;
	case "pinApp":
		pinApp();
		break;
	case "areAppsPinned":
		areAppsPinned();
		break;
	case 'checkModifiedCode':
		checkModifiedCode();
		break;
	case "pinnedApps":
		pinnedApps();
		break;
	case 'displayTags':
		displayTags();
		break;
	case 'statistics':
		statistics();
		break;
	case 'showModeration':
		showModeration();
		break;
	case 'saveIgnoredRepos':
		saveIgnoredRepos();
		break;
	case 'clearTempForReload':
		clearTempForReload();
		break;
	case 'saveSettings':
		saveSettings();
		break;
	case 'feedHasFeatured':
		feedHasFeatured();
		break;
	case 'populateAutoComplete':
		populateAutoComplete();
		break;
	case 'caChangeLog':
		caChangeLog();
		break;
	case 'get_categories':
		get_categories();
		break;
	case 'getPopupDescription':
		caRequireSkin();
		getPopupDescription();
		break;
	case 'getRepoDescription':
		caRequireSkin();
		getRepoDescription();
		break;
	case 'getTemplateDiff':
		/* Dev-mode Diff button only — lazy-load so day-to-day requests don't
		   pay the parse cost for the ~320-line diff backend nobody else hits. */
		require_once __DIR__ . "/diff.php";
		getTemplateDiff();
		break;
	case 'getDevRawURL':
		/* Dev-mode Plugin/Template buttons: fetch the URL server-side and feed
		   it into the diff modal overlay (also handles LIBXML_NOENT decoding
		   for the Plugin button's two-column raw / decoded view). */
		getDevRawURL();
		break;
	case 'getRepoDuplicates':
		/* Dev + admin only: render the duplicate-Name templates for a single
		   repo into the main cards area. Mirrors get_content's response so the
		   client can hand it straight to updateDisplay(). */
		caRequireSkin();
		getRepoDuplicates();
		break;
	case 'startLiveStatsPublisher':
		/* Idempotently spawn the long-running scripts/caLiveStats.php
		   publisher. The sidebar's live-stats panel posts this on open;
		   if the publisher's already running (any tab on any browser
		   keeping it warm), this is a no-op. publish() in the script
		   self-terminates ~10s after the last subscriber drops. */
		startLiveStatsPublisher();
		break;
	case 'caFetchSidebarSource':
		/* Sidebar README/Changes loader: fetch over PHP (avoids client-side
		   CORS failures from repo hosts that don't set Access-Control-Allow-
		   Origin) and cache to templates-community keyed by RepoName so
		   repeat opens are a disk hit. */
		caFetchSidebarSource();
		break;
	case 'caFetchContainerReleases':
		caFetchContainerReleases();
		break;
	case 'caFetchPluginCommits':
		caFetchPluginCommits();
		break;
	case 'createXML':
		createXML();
		break;
	case 'createDockerNetwork':
		createDockerNetwork();
		break;
	case 'checkMultiPortConflicts':
		checkMultiPortConflicts();
		break;
	case 'switchLanguage':
		switchLanguage();
		break;
	case 'remove_multiApplications':
		remove_multiApplications();
		break;
	case 'getCategoriesPresent':
		getCategoriesPresent();
		break;
	case 'changeFavourites':
		changeFavourites();
		break;
	case 'getFavourites':
		getFavourites();
		break;
	case 'favouriteApps':
		favouriteApps();
		break;
	case 'changeSortOrder':
		changeSortOrder();
		break;
	case 'getSortOrder':
		getSortOrder();
		break;
	case 'defaultSortOrder':
		defaultSortOrder();
		break;
	case 'javascriptError':
		javascriptError();
		break;
	case 'downloadDebugging':
		downloadDebugging();
		break;
	case 'onStartupScreen':
		onStartupScreen();
		break;
	case 'convert_docker':
		convert_docker();
		break;
	case 'search_dockerhub':
		caRequireSkin();
		search_dockerhub();
		break;
	case 'showInApps':
		caRequireSkin();
		showInApps();
		break;
	case 'getLastUpdate':
		postReturn(['lastUpdate'=>getLastUpdate(getPost("ID","Unknown"))]);
		break;
	case 'enableActionCentre':
		enableActionCentre();
		break;
	case 'getOrphanedImages':
		getOrphanedImages();
		break;
	case 'keepOrphanedImage':
		keepOrphanedImage();
		break;
	case 'showKeptImages':
		showKeptImages();
		break;
	case 'clearKeptImages':
		clearKeptImages();
		break;
	case 'removeOrphanedImage':
		removeOrphanedImage();
		break;
	case 'checkRequirements':
		checkRequirements();
		break;
	case 'saveMultiPluginPending':
		saveMultiPluginPending();
		break;
	case 'clearMultiPluginPending':
		clearMultiPluginPending();
		break;
	case 'downloadStatistics':
		downloadStatistics();
		break;
	case 'checkPluginInProgress':
		checkPluginInProgress();
		break;
	case 'dropInfoCache':
		/* Fire-and-forget cache invalidation from JS. Used by saveState /
		   restoreState, init, the ca_browser_back_helper.page child-page detection, etc.
		   Server-side action paths drop the cache inline; this is for the
		   client-driven spots. */
		caDropInfoCache();
		postReturn(['status'=>'ok']);
		break;
	###############################################
	# Return an error if the action doesn't exist #
	###############################################
	default:
		postReturn(["error"=>"Unknown post action ".htmlspecialchars($_POST['action'])]);
		break;
}
/**
 * Download and merge the application feed into local template caches.
 *
 * Initial-load is slim only — downloads `applicationFeed-small.json` from
 * the CA server. If it fails the user sees the standard download-failed
 * response; we never fall back to the full `applicationFeed.json` here.
 * The full feed is fetched asynchronously by
 * the `hydrateFullFeed` action (triggered from JS post-`force_update`),
 * which fills in the on-disk full cache so install-time port-conflict
 * detection and createXML have Config available.
 *
 * Returns 'slim' on success, false on failure.
 *
 * DownloadApplicationFeed() must run before community template merge so private repos apply correctly.
 *
 * @return false|string
 */
function DownloadApplicationFeed() {
	exec("rm -rf ".escapeshellarg(CA_PATHS['tempFiles']));
	@mkdir(CA_PATHS['tempFiles'],0777,true);
	@unlink(CA_PATHS['downloadLocks']);
	@mkdir(CA_PATHS['templates-community'],0777,true);

	$downloadURL = randomFile();
	/* ca_gettingTemplates publish (the "other tab updated the feed" trigger)
	   has moved into writeGlobals via signalFeedReady() — fires when the
	   small cache lands. The background full-feed hydrate writes only the
	   full cache and stays silent so it doesn't double-fire. */

	/* Slim feed. 10-minute cURL timeout / shared=false: per-request
	   tempfile, so we don't want download_url to serialize unrelated calls. */
	$smallFeed = download_json(caFeedPath('application-feed-small'), $downloadURL, 600, false);
	$currentFeed = (($GLOBALS['caSettings']['useCloudflareCDN'] ?? "no") === "yes")
		? "Cloudflare CDN (slim)"
		: "Primary Server (slim)";
	if ( ! is_array($smallFeed['applist'] ?? null) || empty($smallFeed['applist']) ) {
		/* Don't unlink $downloadURL on failure — leave the raw bytes
		   (preserved by download_json under $shared=false) on disk so
		   buildDownloadFailureResponse can read them for the
		   partial-download hint + json_last_error_msg detail. */
		@unlink(CA_PATHS['currentServer']);
		ca_file_put_contents(CA_PATHS['appFeedDownloadError'],$downloadURL);
		return false;
	}
	@unlink($downloadURL);

	$result = processApplicationFeed($smallFeed, $currentFeed) ? 'slim' : false;
	return $result;
}

/**
 * Apply CA's per-template transformations to a freshly-downloaded feed and
 * persist the auxiliary files (categoryList / repositoryList / extraBlacklist
 * / extraDeprecated / lastUpdated-old / invalidXML / currentServer). Sets
 * `$GLOBALS['templates']` to the processed array so the caller can run
 * moderation and writeGlobals afterwards.
 *
 * Used by both `DownloadApplicationFeed()` (initial load) and
 * `hydrateFullFeedWork()` (background full-feed pull after a slim-feed success).
 *
 * @param array $ApplicationFeed Decoded JSON: applist, categories, repositories, blacklisted, deprecated, last_updated_timestamp
 * @param string $currentFeed Label written to currentServer (Primary / Local / slim)
 * @return bool
 */
function processApplicationFeed(array $ApplicationFeed, string $currentFeed): bool {
	ca_file_put_contents(CA_PATHS['currentServer'],$currentFeed);
	$i = 0;
	$lastUpdated['last_updated_timestamp'] = $ApplicationFeed['last_updated_timestamp'] ?? null;
	writeJsonFile(CA_PATHS['lastUpdated-old'],$lastUpdated);

	/* User-curated ignore list (set in the moderation Repository view) — any
	   template whose Repo/RepoName matches gets stamped hideFromCA so the
	   block right below drops it from the feed. */
	$ignoredRepos = readJsonFile(CA_PATHS['ignoredRepos'], []);
	$ignoredRepos = is_array($ignoredRepos) ? array_flip(array_filter($ignoredRepos, "is_string")) : [];

	$invalidXML = [];
	$usedTemplatePaths = [];
	foreach ($ApplicationFeed['applist'] as $o) {
		if ( (! isset($o['Repository']) ) && (! isset($o['Plugin']) ) && (!isset($o['Language']) )){
			$invalidXML[] = $o;
			continue;
		}
		$repoName = $o['Repo'] ?? null;
		if ( $repoName && isset($ignoredRepos[$repoName]) ) {
			$o['hideFromCA'] = true;
		}
		if ( $o['hideFromCA'] ?? false )
			continue;

		$o['CategoryList'] = $o['CategoryList'] ?? [];
		if ( $o['CategoryList'] ) {
			$o['Category'] = $o['Category'] ?? "";
			foreach ($o['CategoryList'] as $cat) {
				$cat = str_replace("-",":",$cat);
				if ( ! strpos($cat,":") )
					$cat .= ":";
				$o['Category'] .= "$cat ";
			}
		}

		$o['Category'] = $o['Category'] ?? "";
		$o['Category'] = trim($o['Category']);
		if ( ! $o['Category'] )
			$o['Category'] = "Other:";


		if ( $o['RecommendedRaw'] ?? null) {
			$o['RecommendedDate'] = strtotime($o['RecommendedRaw']);
			$o['Category'] .= " spotlight:";
		}

		if ( $o['Language'] ?? null) {
			$o['Category'] = "Language:";
			$o['Compatible'] = true;
			$o['Repository'] = "library/";
		}

		# Move the appropriate stuff over into a CA data file
		$o['ID']            = $i;
		$o['Displayable']   = true;
		$o['Author']        = getAuthor($o);
		$o['DockerHubName'] = strtolower($o['Name']);
		$o['RepoName']      = $o['Repo'];
		$o['SortAuthor']    = $o['Author'];
		$o['SortName']      = str_replace("-"," ",$o['Name']);
		$o['SortName']      = preg_replace('/\s+/',' ',$o['SortName']);
		$o['random']        = rand();

		$o = caRemoveNetworkWarning($o);
		if ( $o['CAComment'] ?? null) {
				$tmpComment = explode("&zwj;",$o['CAComment']);  // non printable delimiter character
				$o['CAComment'] = "";
				foreach ($tmpComment as $comment) {
					if ( $comment )
						$o['CAComment'] .= tr($comment)."  ";
				}
		}
		if ( $o['RequiresFile'] ?? null) $o['RequiresFile'] = trim($o['RequiresFile']);
		if ( $o['Requires'] ?? null) 		$o['Requires'] = trim($o['Requires']);

		$des = $o['OriginalOverview'] ?? ($o['Overview']??null);
		$des = ($o['Language']??null) ? ($o['Description']??null) : $des;
		if ( ! $des && ($o['Description']??null) )
			$des = $o['Description'];
		if ( ! ($o['Language']??null) ) {
			$des = (string)($des ?? "");
			$des = str_replace(["[","]"],["<",">"],$des);
			$des = str_replace("\n","  ",$des);
			$des = html_entity_decode($des);
		}

		if ( $o['PluginURL'] ?? null ) {
			/* Some legacy plugin feed entries don't carry PluginAuthor; null-
			   coalesce to "" so the assignment doesn't emit an
			   undefined-index warning on every feed-process pass. */
			$o['Author']        = (string)($o['PluginAuthor'] ?? "");
			$o['Repository']    = $o['PluginURL'];
		}

		$o['Blacklist'] = ($o['CABlacklist']??null) ? true : ($o['Blacklist']??false);
		if ( ($o['UpdateMinVer'] ?? "") && version_compare($o['UpdateMinVer'],$o['MinVer'] ?? "",">") )
			$o['MinVer'] = $o['UpdateMinVer'];
		$tag = explode(":",$o['Repository']);
		if (! isset($tag[1]))
			$tag[1] = "latest";
		$basePath = CA_PATHS['templates-community']."/".alphaNumeric($o['RepoName'])."/".alphaNumeric($o['Author'])."-".alphaNumeric($o['Name'])."-".preg_replace('/[^A-Za-z0-9_.-]/', '_', $tag[1]);
		$o['Path'] = $basePath.".xml";
		/* XML files are created later, so reserve paths in memory rather than
		   checking disk. Start fresh on each pass so full-feed hydration assigns
		   the same paths as the slim feed, even if XML files now exist. */
		$suffix = 1;
		while (isset($usedTemplatePaths[$o['Path']])) {
			$o['Path'] = $basePath."-".$suffix++.".xml";
		}
		$usedTemplatePaths[$o['Path']] = true;

		$o = fixTemplates($o);
		if ( ! $o ) continue;

		$o['Category'] = str_replace("Status:Beta","",$o['Category']);    # undo changes LT made to my xml schema for no good reason
		$o['Category'] = str_replace("Status:Stable","",$o['Category']);
		$myTemplates[$i] = $o;

		$ApplicationFeed['repositories'][$o['RepoName']]['downloads'] = $ApplicationFeed['repositories'][$o['RepoName']]['downloads'] ?? 0;
		$ApplicationFeed['repositories'][$o['RepoName']]['trending'] = $ApplicationFeed['repositories'][$o['RepoName']]['trending'] ?? 0;

		$ApplicationFeed['repositories'][$o['RepoName']]['downloads']++;
		$ApplicationFeed['repositories'][$o['RepoName']]['trending'] += $o['trending']??null;
		if ( ($o['ModeratorComment'] ?? "") != "Duplicated Template" ) {
			$oFirstSeen = $o['FirstSeen'] ?? null;
			if ($oFirstSeen !== null) {
				$repoFirstSeen = $ApplicationFeed['repositories'][$o['RepoName']]['FirstSeen'] ?? null;
				if ($repoFirstSeen !== null) {
					if ($oFirstSeen < $repoFirstSeen) {
						$ApplicationFeed['repositories'][$o['RepoName']]['FirstSeen'] = $oFirstSeen;
					}
				} else {
					$ApplicationFeed['repositories'][$o['RepoName']]['FirstSeen'] = $oFirstSeen;
				}
			}
		}
		if ( is_array($o['Branch']??null) ) {
			if ( ! isset($o['Branch'][0]) ) {
				$tmp = $o['Branch'];
				unset($o['Branch']);
				$o['Branch'][] = $tmp;
			}
			foreach($o['Branch'] as $branch) {
				if ( is_array($branch['Tag'] ?? null) ) // if someone listed the same tag twice, drop the tag altogether
					continue;
				$subBranch = $o;
				$masterRepository = explode(":",$subBranch['Repository']);
				if ( ! ($branch['Tag']??null) ) {
					continue;
				}
				if ( (!isset($masterRepository[1]) && ($branch['Tag']??null) == "latest" ) || (isset($masterRepository[1]) && ($branch['Tag']??null) == $masterRepository[1]) ) {
				//debug("Default tag is latest, but branch is also latest.  Skipping {$o['RepoName']} {$subBranch['Repository']} {$branch['Tag']}");
				continue;
				}
				$i = ++$i;

				$o['BranchDefault'] = $masterRepository[1] ?? null;

				$subBranch['Repository'] = $masterRepository[0].":". ($branch['Tag'] ?? ""); #This takes place before any xml elements are overwritten by additional entries in the branch, so you can actually change the repo the app draws from
				$subBranch['BranchName'] = $branch['Tag'] ?? "";
				$subBranch['BranchDescription'] = ($branch['TagDescription'] ?? "") ?: ($branch['Tag'] ?? "");
				$subBranch['Path'] = CA_PATHS['templates-community']."/".$i.".xml";
				$subBranch['Displayable'] = false;
				$subBranch['ID'] = $i;
				$subBranch['Overview'] = $o['OriginalOverview'] ?? $o['Overview'];
				$subBranch['Description'] = $o['OriginalDescription'] ?? ($o['Description']??null);
				$replaceKeys = array_diff(array_keys($branch),["Tag","TagDescription","Path","ID","Displayable","RepoName"]);
				foreach ($replaceKeys as $key) {
					$subBranch[$key] = $branch[$key];
				}
				unset($subBranch['Branch']);
				$myTemplates[$i] = $subBranch;
				$o['BranchID'][] = $i;
			}
		}
		unset($o['Branch']);
		if ( $o['OriginalOverview']??null ) {
			$o['Overview'] = $o['OriginalOverview'];
			unset($o['OriginalOverview']);
			unset($o['Description']);
		}
		if ( $o['OriginalDescription']??null ) {
			$o['Description'] = $o['OriginalDescription'];
			unset($o['OriginalDescription']);
		}
		$myTemplates[$o['ID']] = $o;
		$i = ++$i;

	}

	if ( $invalidXML )
		writeJsonFile(CA_PATHS['invalidXML_txt'],$invalidXML);
	else
		@unlink(CA_PATHS['invalidXML_txt']);

	$GLOBALS['templates'] = $myTemplates;
	writeJsonFile(CA_PATHS['categoryList'],$ApplicationFeed['categories']);

	foreach ($ApplicationFeed['repositories'] as &$repo) {
		if ( $repo['downloads'] ?? false ) {
			$repo['trending'] = $repo['trending'] / $repo['downloads'];
		}
	}

	writeJsonFile(CA_PATHS['repositoryList'],$ApplicationFeed['repositories']);
	writeJsonFile(CA_PATHS['extraBlacklist'],$ApplicationFeed['blacklisted']);
	writeJsonFile(CA_PATHS['extraDeprecated'],$ApplicationFeed['deprecated']);

	updatePluginSupport($myTemplates);
	/* haveTemplates touch + ca_publish are handled by signalFeedReady()
	   inside writeGlobals — fires the moment the small cache is on disk
	   so other tabs can reload, regardless of whether the slim path or
	   the full-feed fallback ran. The hydrate path writes only the full
	   cache and stays silent so we don't double-fire. */

	return true;
}

/**
 * Inner worker for the background hydrate. Pulls the full `applicationFeed.json`
 * from the CA server, runs the same per-template pipeline
 * `DownloadApplicationFeed()` runs, applies moderation, and writes both
 * templates caches so install-time port-conflict detection and createXML
 * have Config available.
 *
 * Returns one of "already_fresh" | "ok" | "failed" | "refresh_required" without touching the
 * HTTP response, so it's safe to call from createXML's synchronous
 * safety-net path as well as from the `hydrateFullFeed` action handler.
 */
function hydrateFullFeedWork(float $waitSeconds = 60): string {
	/* One time limit for every wait and download below. nginx drops a request after
	   640 seconds, and the page treats a dropped request as a fatal error. */
	$deadline = microtime(true) + 600;
	$result = caWithFeedLock(function () use ($deadline) {
		return hydrateFullFeedLocked($deadline);
	}, $waitSeconds, CA_PATHS['fullFeedLock']);
	return $result === false ? 'failed' : $result;
}

/**
 * Download the full feed, then publish it. Runs under the full feed lock.
 *
 * The feed lock is only taken to publish. Holding it for the download would make
 * force_update, and so every newly opened CA tab, wait for the full feed.
 *
 * @param  float $deadline When to stop, as a microtime(true) value.
 * @return string "already_fresh" | "ok" | "failed" | "refresh_required"
 */
function hydrateFullFeedLocked(float $deadline): string {
	clearstatcache();
	$devMode = ($GLOBALS['caSettings']['dev'] ?? null) === "yes";
	/* tempFiles gets wiped on every DownloadApplicationFeed() entry, so the
	   full cache file's mere existence means it was written by either a
	   full-feed download or a prior hydrate — no stale state to worry about.
	   Exception: in dev mode the Diff/CA buttons need the raw applicationFeed
	   snapshot (written below). If dev mode was turned on after a non-dev
	   hydrate already built the full cache, that snapshot is missing — so don't
	   short-circuit until it exists, otherwise the buttons never appear. */
	if ( is_file(CA_PATHS['community-templates-info-full']) && ( ! $devMode || is_file(CA_PATHS['rawAppFeed']) ) ) {
		return 'already_fresh';
	}

	/* Another tab can refresh the small feed during the download. Try once more
	   against the new one before asking for a reload. */
	for ($attempt = 1; ; $attempt++) {
		$startedWith = readJsonFile(CA_PATHS['lastUpdated-old']);
		$secondsLeft = (int)($deadline - microtime(true));
		if ($secondsLeft < 1) return 'failed';
		/* No temp file: force_update can wipe tempFiles while this runs. */
		$ApplicationFeed = download_json(caFeedPath('application-feed'), "", $secondsLeft, false);
		if (!is_array($ApplicationFeed['applist'] ?? null) || empty($ApplicationFeed['applist'])
			|| !isset($ApplicationFeed['last_updated_timestamp'])) {
			return 'failed';
		}
		/* force_update can hold this lock for as long as its own download takes.
		   Giving up early would throw away a finished download. */
		$status = caWithFeedLock(function () use ($ApplicationFeed, $devMode) {
			return publishFullFeed($ApplicationFeed, $devMode);
		}, max(0, $deadline - microtime(true)));
		if ($status === false) return 'failed';
		$current = readJsonFile(CA_PATHS['lastUpdated-old']);
		if ($status !== 'refresh_required' || $attempt > 1 || $deadline - microtime(true) < 1
			|| !isset($current['last_updated_timestamp']) || $current == $startedWith) {
			return $status;
		}
		unset($ApplicationFeed);
	}
}

/**
 * Write the full templates cache from a downloaded full feed. Runs under the feed lock.
 *
 * @param  array<string,mixed> $ApplicationFeed Decoded full feed.
 * @param  bool                $devMode         Also keep the raw feed for the dev mode buttons.
 * @return string "ok" | "failed" | "refresh_required" when the small feed is from another generation
 */
function publishFullFeed(array $ApplicationFeed, bool $devMode): string {
	$generation = readJsonFile(CA_PATHS['lastUpdated-old']);
	if (!isset($generation['last_updated_timestamp'])
		|| (string)$generation['last_updated_timestamp'] !== (string)$ApplicationFeed['last_updated_timestamp']) {
		return 'refresh_required';
	}
	/* Dev mode: keep the raw feed so the Diff/Plugin/Template modals don't
	   have to re-download it. */
	if ( $devMode ) {
		writeJsonFile(CA_PATHS['rawAppFeed'], $ApplicationFeed);
	}

	$label = (($GLOBALS['caSettings']['useCloudflareCDN'] ?? "no") === "yes")
		? "Cloudflare CDN (full)"
		: "Primary Server (full)";
	if ( ! processApplicationFeed($ApplicationFeed, $label) ) {
		return 'failed';
	}

	/* Run moderation on the freshly-downloaded full templates so the
	   on-disk full cache mirrors what force_update's full-feed branch
	   would produce. The small cache was already written by the slim
	   path that preceded us — don't overwrite it here. No feed-ready
	   signal: that fired when writeGlobals wrote the small cache; the
	   full-cache hydrate is silent so subscribers don't double-reload. */
	moderateTemplates();
	/* Installs wait for this file, so a failed write must not be reported as ready. */
	return writeJsonFile(CA_PATHS['community-templates-info-full'], $GLOBALS['templates']) ? 'ok' : 'failed';
}

/**
 * Background hydrate action — wraps hydrateFullFeedWork() with the standard
 * postReturn payload. Triggered by JS once `force_update` returns success.
 * Safe to call unconditionally; the worker short-circuits with
 * "already_fresh" when the full cache is already on disk.
 */
function hydrateFullFeed() {
	/* Wait as long as a download may take: another tab may be running it. */
	$status = hydrateFullFeedWork(600);
	postReturn(['status' => $status, 'feedMismatch' => $status === 'refresh_required']);
}

/**
 * List the plugins behind each duplicated plugin file name.
 *
 * @param  array<int,array<string,mixed>> $templates
 * @param  array<int,int|string>          $filenames
 * @return array<int,array{filename:string,entries:array<int,string>}>
 */
function caPluginFileDuplicates(array $templates, array $filenames): array {
	$entries = array_fill_keys($filenames, []);
	foreach ($templates as $template) {
		$filename = basename($template['PluginURL'] ?? "");
		if (isset($entries[$filename])) {
			$entries[$filename][] = trim(($template['Author'] ?? "")." - ".($template['Name'] ?? ""));
		}
	}

	$duplicates = [];
	foreach ($entries as $filename => $plugins) {
		$duplicates[] = ["filename" => (string)$filename, "entries" => $plugins];
	}
	return $duplicates;
}

/**
 * List the docker templates whose image is also used by another template.
 *
 * Counts each image once up front. Comparing every template with every other
 * one took seconds. The registry and :latest are ignored, and branch,
 * blacklisted and deprecated templates do not count as a use.
 *
 * @param  array<int,array<string,mixed>> $templates
 * @return array<int,string>
 */
function caDockerImageDuplicates(array $templates): array {
	$registries = ["lscr.io/","ghcr.io/"];
	$uses = [];
	foreach ($templates as $template) {
		if (($template['BranchName'] ?? false) || ($template['Blacklist'] ?? false) || ($template['Deprecated'] ?? false)) continue;
		$image = str_replace(":latest", "", str_replace($registries, "", $template['Repository'] ?? ""));
		$uses[$image] = ($uses[$image] ?? 0) + 1;
	}

	$duplicates = [];
	foreach ($templates as $template) {
		$repository = str_replace(":latest", "", $template['Repository'] ?? "");
		if (!$repository || ($template['Language'] ?? false)) continue;
		if (($uses[str_replace($registries, "", $repository)] ?? 0) > 1) {
			$duplicates[] = "Duplicated Template: ".($template['RepoName'] ?? "")." - ".$repository." - ".($template['Name'] ?? "");
		}
	}
	return $duplicates;
}

/**
 * Return moderation/statistics details for sidebar popups.
 *
 * Routes on POST['script'] ∈ {Repository, Invalid, Fixed} and returns an array
 * structured for the moderation pane. Calls postReturn() which echoes JSON.
 *
 * @return void
 */
function showModeration() {
	$script = getPost("script", "");
	$allowedScripts = ["Repository", "Invalid", "Fixed"];
	if ( ! in_array($script, $allowedScripts, true) ) {
		postReturn(["moderationType" => $script, "data" => []]);
		return;
	}

	switch ($script) {
		case "Repository":
			$repositories = readJsonFile(CA_PATHS['repositoryList'], []);
			$repos = [];
			foreach ((array)$repositories as $name => $repo) {
				$url = is_array($repo) ? ($repo['url'] ?? "") : "";
				if ($url) {
					$repos[] = ["name" => (string)$name, "url" => (string)$url];
				}
			}
			usort($repos, function($a, $b) {
				return strnatcasecmp($a['name'], $b['name']);
			});
			$ignored = readJsonFile(CA_PATHS['ignoredRepos'], []);
			$ignored = is_array($ignored) ? array_values(array_filter($ignored, "is_string")) : [];
			postReturn(["moderationType" => $script, "data" => ["repositories" => $repos, "ignored" => $ignored]]);
			return;

		case "Invalid":
			$invalidTemplates = readJsonFile(CA_PATHS['invalidXML_txt'], []);
			if ( ! is_array($invalidTemplates) || ! count($invalidTemplates) ) {
				postReturn(["moderationType" => $script, "data" => ["items" => []]]);
				return;
			}
			ksort($invalidTemplates, SORT_NATURAL | SORT_FLAG_CASE);
			$items = [];
			foreach ($invalidTemplates as $template => $errors) {
				$title = (string)$template;
				$details = [];
				if (is_array($errors)) {
					$templatePath = $errors['TemplatePath'] ?? $errors['templatePath'] ?? $errors['templatepath'] ?? null;
					if ($templatePath) {
						$title = str_replace("/tmp/GitHub/repositoryClone/", "", (string)$templatePath);
					}
					$errorList = $errors['errors'] ?? $errors['Errors'] ?? null;
					if (is_array($errorList) && count($errorList)) {
						$details[] = ["label" => "errors", "value" => "", "isSubRule" => false];
						foreach ($errorList as $errorEntry) {
							$details[] = ["label" => "", "value" => $errorEntry, "isSubRule" => true];
						}
					}
					foreach ($errors as $key => $value) {
						$keyLower = strtolower((string)$key);
						if ($keyLower === "templatepath" || $keyLower === "errors" || $keyLower === "firstseen") {
							continue;
						}
						if (is_int($key)) {
							$details[] = ["label" => "", "value" => $value, "isSubRule" => false];
						} else {
							$details[] = ["label" => (string)$key, "value" => $value, "isSubRule" => false];
						}
					}
				} else {
					$details[] = ["label" => "", "value" => $errors, "isSubRule" => false];
				}
				if (!count($details)) {
					$details[] = ["label" => "", "value" => "—", "isSubRule" => false];
				}
				$items[] = ["title" => $title, "details" => $details];
			}
			postReturn([
				"moderationType" => $script,
				"data" => [
					"intro" => tr("These templates are invalid and the application they are referring to is unknown"),
					"items" => $items
				]
			]);
			return;

		case "Fixed":
			$fixedTemplates = readJsonFile(CA_PATHS['fixedTemplates_txt'], []);
			$repositories = [];
			if (is_array($fixedTemplates) && count($fixedTemplates)) {
				ksort($fixedTemplates, SORT_NATURAL | SORT_FLAG_CASE);
				foreach (array_keys($fixedTemplates) as $repository) {
					$repoItems = [];
					$fixCount = 0;
					foreach ((array)$fixedTemplates[$repository] as $repo => $errors) {
						$errorList = [];
						foreach ((array)$errors as $error) {
							$errorList[] = (string)$error;
						}
						$fixCount += count($errorList);
						$repoItems[] = ["name" => (string)$repo, "errors" => $errorList];
					}
					$repositories[] = [
						"name" => (string)$repository,
						"fixCount" => $fixCount,
						"items" => $repoItems
					];
				}
			}

			$templates = $GLOBALS['templates'] ?? [];
			$dupeList = readJsonFile(CA_PATHS['pluginDupes'], []);
			$pluginDupes = $dupeList ? caPluginFileDuplicates($templates, array_keys((array)$dupeList)) : [];
			$duplicateRepos = caDockerImageDuplicates($templates);

			postReturn([
				"moderationType" => $script,
				"data" => [
					"intro" => tr("All of these errors found have been fixed automatically"),
					"notes" => tr("Note that many of these errors can be avoided by following the directions"),
					"helpUrl" => "https://forums.unraid.net/topic/57181-real-docker-faq/#comment-566084",
					"repositories" => $repositories,
					"pluginDupesTitle" => tr("The following plugins have duplicated filenames and are not able to be installed simultaneously:"),
					"pluginDupes" => $pluginDupes,
					"duplicateReposTitle" => tr("The following docker applications refer to the same docker repository but may have subtle changes in the template to warrant this"),
					"duplicateRepos" => $duplicateRepos
				]
			]);
			return;
	}
}

/**
 * Persist the moderation Repository view's user-toggled ignore list to the flash drive.
 *
 * Posted as JSON via POST['ignored']; normalized to a unique sorted string list
 * and written to CA_PATHS['ignoredRepos'] (or unlinked when empty). When the
 * list changes, also wipes /tmp/$CA so the next page load re-downloads the feed.
 * Calls postReturn() with a status JSON payload.
 *
 * @return void
 */
function saveIgnoredRepos() {
	$raw = getPost("ignored", "[]");
	$decoded = json_decode($raw, true);
	if ( ! is_array($decoded) ) {
		$decoded = [];
	}
	/* Normalize to a unique, sorted, string-only list — defensive against the
	   client posting duplicates / non-strings. */
	$decoded = array_values(array_unique(array_filter($decoded, "is_string")));
	sort($decoded, SORT_NATURAL | SORT_FLAG_CASE);

	/* Compare against the on-disk version so we only invalidate caches when
	   the list actually changed (a normal close-without-toggling shouldn't
	   nuke /tmp/$CA or kick the user back to home). */
	$existing = readJsonFile(CA_PATHS['ignoredRepos'], []);
	$existing = is_array($existing) ? array_values(array_filter($existing, "is_string")) : [];
	sort($existing, SORT_NATURAL | SORT_FLAG_CASE);

	if ( $existing === $decoded ) {
		postReturn(["ok" => true, "changed" => false, "count" => count($decoded)]);
		return;
	}

	/* Empty list → unlink the file rather than persisting `[]` so we don't
	   leave an empty marker on the flash. Otherwise write the new list. */
	if ( empty($decoded) ) {
		if ( file_exists(CA_PATHS['ignoredRepos']) ) {
			@unlink(CA_PATHS['ignoredRepos']);
		}
	} else {
		writeJsonFile(CA_PATHS['ignoredRepos'], $decoded);
	}
	/* The /tmp wipe that forces a feed rebuild is deferred to the
	   clearTempForReload action — for this path the client fires it only after
	   the 5-second reload-notice banner elapses, so nothing destructive happens
	   while the user is still on the page. Here we only persist the new ignore list. */
	postReturn(["ok" => true, "changed" => true, "count" => count($decoded), "restart" => true]);
}

/**
 * Wipe the CA working temp tree ('/tmp/$CA', the parent of tempFiles) so the
 * next page load re-downloads the feed and re-runs DownloadApplicationFeed()
 * with the current ignore list in effect.
 *
 * Split out of saveIgnoredRepos() so the destructive wipe can be deferred to
 * the end of the client's reload-notice countdown rather than firing the moment
 * a repository is toggled. The Clear Cache button on the Statistics view calls
 * it immediately, before its countdown. Does nothing while the feed is
 * downloading.
 *
 * @return void
 */
function clearTempForReload() {
	/* Feed is currently downloading, leave everything alone. */
	if ( is_file(CA_PATHS['gettingTemplates']) && ! is_file(CA_PATHS['haveTemplates']) ) {
		postReturn(["ok" => false]);
		return;
	}
	exec("rm -rf ".escapeshellarg(dirname(CA_PATHS['tempFiles'])));
	postReturn(["ok" => true]);
}

/**
 * Persist the CA settings toggles posted from the Settings sidebar.
 *
 * Replaces the old dynamix form → /update.php → progressFrame submit, whose
 * iframe completion reloaded the page before the reload-notice countdown could
 * run. Accepts only the boolean switches the Settings panel actually renders,
 * only with boolean values, and merges them into the saved cfg (read raw so
 * runtime-only keys aren't added to it).
 *
 * @return void
 */
function saveSettings() {
	/* Complete factory reset (the Settings panel "Delete all setting files"
	   toggle): drop the saved settings cfg plus the pinned apps, the favourite repositories, the accepted-
	   warning marker, the admin marker, the ignored-repositories list and the kept images, wipe
	   the /tmp cache tree, and skip writing the toggles. The page reload that
	   follows then comes up on stock defaults. */
	if ( getPost("caFactoryReset", "") === "1" ) {
		@unlink(CA_PATHS['pluginSettings']);
		@unlink(CA_PATHS['pinnedV2']);
		@unlink(CA_PATHS['favouriteRepos']);
		@unlink(CA_PATHS['warningAccepted']);
		@unlink(CA_PATHS['caAdmin']);
		@unlink(CA_PATHS['jsonFormat']);
		@unlink(CA_PATHS['ignoredRepos']);
		@unlink(CA_PATHS['keptImages']);
		/* hideFromCA (from ignored repos) is baked into cached templates during
		   feed processing, so clear the /tmp cache dir too, otherwise ignored
		   repos stay hidden after the reset until the next feed refresh. */
		exec("rm -rf ".escapeshellarg(dirname(CA_PATHS['tempFiles'])));
		postReturn(["ok" => true]);
		return;
	}
	/* This preference is deliberately volatile and never added to the flash cfg.
	   Check existing admin status before applying any posted developer setting. */
	if (caIsAdmin()) {
		$format = getPost('fileFormat', null);
		clearstatcache(true, CA_PATHS['jsonFormat']);
		if ($format === 'JSON') {
			if (!@touch(CA_PATHS['jsonFormat'])) {
				postReturn(['ok' => false]);
				return;
			}
		} elseif ($format === 'Serialized' && is_file(CA_PATHS['jsonFormat'])) {
			if (!@unlink(CA_PATHS['jsonFormat'])) {
				postReturn(['ok' => false]);
				return;
			}
		}
	}
	$cfg     = @parse_ini_file(CA_PATHS['pluginSettings']) ?: [];
	$allowed = ["yes", "no", "true", "false"];
	/* Snapshot the value the user currently sees for any toggle whose change
	   must invalidate the cached feed. useCloudflareCDN selects which application
	   feed CA downloads, so flipping it has to wipe the /tmp cache tree and force
	   a fresh download on the reload that follows. caSettings is the merged
	   default.cfg + saved cfg, so it reflects what the rendered switch was set to. */
	$oldCloudflareCDN = (string)($GLOBALS['caSettings']['useCloudflareCDN'] ?? "no");
	/* Explicit allowlist of the switches in the Settings panel
	   (caSettingSwitchInputs in skin.html) — keep in sync with that form. Using
	   this instead of every default.cfg key stops a crafted POST from flipping
	   non-UI settings (eg. `debugging`) that happen to be booleans. */
	$switches = [
		"defaultReinstall", "updateCheck",
		"displayUsageGraphs", "hideDeprecated", "hideIncompatible",
		"featuredDisable", "adjustPorts", "dev", "autoplayVideos",
		"useCloudflareCDN",
	];
	foreach ($switches as $key) {
		$posted = getPost($key, null);
		if ($posted === null) continue;
		$posted = (string)$posted;
		if (in_array($posted, $allowed, true)) {
			$cfg[$key] = $posted;
		}
	}
	$postedOrder = getPost("homeSectionOrder", null);
	if ( $postedOrder !== null ) {
		/* Store the default order as empty so it follows any later change to it. */
		$order = caHomeSectionOrder((string)$postedOrder);
		$cfg['homeSectionOrder'] = $order === caHomeSectionOrder("") ? "" : implode(",", $order);
	}
	write_ini_file(CA_PATHS['pluginSettings'], $cfg);

	/* Feed-source toggle changed -> drop the cached feed tree
	   (/tmp/community.applications) so the post-save page reload re-downloads
	   from the newly-selected feed instead of serving the stale cache. Same
	   cache wipe the factory reset above performs. Also clear the haveTemplates
	   ready-sentinel — it lives at /tmp/ca_haveTemplates (outside the wiped
	   tree), so without this the Action Centre and other tabs would still see
	   the feed as ready after the cache underneath it was just dropped. */
	if ( (string)($cfg['useCloudflareCDN'] ?? "no") !== $oldCloudflareCDN ) {
		exec("rm -rf ".escapeshellarg(dirname(CA_PATHS['tempFiles'])));
		@unlink(CA_PATHS['haveTemplates']);
	}

	postReturn(["ok" => true]);
}

/**
 * Tell the Settings "Home page order" popup whether the feed has any Featured apps.
 *
 * @return void
 */
function feedHasFeatured() {
	foreach ($GLOBALS['templates'] as $template) {
		if ( $template['Featured'] ?? false ) {
			postReturn(["featured" => true]);
			return;
		}
	}
	postReturn(["featured" => false]);
}

/**
 * Sync Support URLs in the template list from installed plugin .plg files.
 *
 * @param array<int,array<string,mixed>> $templates
 * @return void
 */
function updatePluginSupport($templates) {
	$plugins = glob("/boot/config/plugins/*.plg");

	foreach ($plugins as $plugin) {
		$pluginURL = (string)@ca_plugin("pluginURL",$plugin,true);
		/* A .plg with no pluginURL attribute must not be searched for: the loose
		   compare inside searchArray would match null against the first docker
		   template that also lacks a PluginURL and hand back the wrong entry. */
		if ( $pluginURL === "" ) {
			continue;
		}
		$pluginEntry = searchArray($templates,"PluginURL",$pluginURL);
		if ( $pluginEntry === false ) {
			$pluginEntry = searchArray($templates,"PluginURL",str_replace("https://raw.github.com/","https://raw.githubusercontent.com/",$pluginURL));
		}
		if ( $pluginEntry !== false && ($templates[$pluginEntry]['PluginURL'] ?? null) ) {
			$xml = simplexml_load_file($plugin);
			if ( ! ($templates[$pluginEntry]['Support'] ?? null) ) {
				continue;
			}
			if ( @ca_plugin("support",$plugin,true) !== $templates[$pluginEntry]['Support'] ) {
				// remove existing support attribute if it exists
				if ( @ca_plugin("support",$plugin,true) ) {
					$existing_support = $xml->xpath("//PLUGIN/@support");
					foreach ($existing_support as $node) {
						unset($node[0]);
					}
				}
				$xml->addAttribute("support",$templates[$pluginEntry]['Support']);
				$dom = new DOMDocument('1.0');
				$dom->preserveWhiteSpace = false;
				$dom->formatOutput = true;
				$dom->loadXML($xml->asXML());
				$pluginXml = $dom->saveXML();
				ca_file_put_contents($plugin, $pluginXml);
			}
		}
	}
	dropAttributeCache();
}

// function getConvertedTemplates() {

//   getGlobals();
// # Start by removing any pre-existing private (converted templates)
//   $templates = &$GLOBALS['templates'];

//   if ( empty($templates) ) return false;

//   if ( ! is_dir(CA_PATHS['convertedTemplates']) ) {
//     return;
//   }

//   $myTemplates = [];
//   foreach ($templates as $template) {
//     if ( ! ($template['Private']??null) )
//       $myTemplates[] = $template;
//   }
//   $appCount = count($myTemplates);
//   $i = $appCount;

//   $privateTemplates = glob(CA_PATHS['convertedTemplates']."*/*.xml");
//   foreach ($privateTemplates as $templateXML) {
//     $o = addMissingVars(readXmlFile($templateXML));
//     if ( ! $o['Repository'] ) continue;

//     $o['Private']      = true;
//     $o['RepoName']     = basename(pathinfo($templateXML,PATHINFO_DIRNAME))." Repository";
//     $o['ID']           = $i;
//     $o['Displayable']  = true;
//     $o['Date']         = ( $o['Date'] ) ? strtotime( $o['Date'] ) : 0;
//     $o['SortAuthor']   = $o['Author'];
//     $o['Compatible']   = versionCheck($o);
//     $o['Description']  = $o['Description'] ?: $o['Overview'];
//     $o['CardDescription'] = strip_tags(trim(markdown($o['Description'])));
//     $o = fixTemplates($o);
//     $myTemplates[$i]  = $o;
//     $i = ++$i;
//   }
//   writeJsonFile(CA_PATHS['community-templates-info'],$myTemplates);
//   $GLOBALS['templates'] = $myTemplates;
// }

/**
 * Build a debugging zip from the CA env snapshot, CA log, and PHP log, returning the served URL.
 *
 * Reads POST['file'] for the zip filename (validated to match the CA-Logging-*.zip
 * pattern), writes a fresh env snapshot (caWriteDebugInfo -> ca.txt), shells out
 * to `zip` with escaped paths, then returns the URL via postReturn().
 *
 * @return void
 */
function downloadDebugging() {
	global $docroot;

	$file = basename((string)getPost("file", ""));
	if (!$file || strpos($file, "CA-Logging-") !== 0 || substr($file, -4) !== ".zip") {
		postReturn(["zip" => ""]);
		return;
	}

	caWriteDebugInfo();
	@copy("/var/log/phplog", "/tmp/phplog.txt");
	$files = array_merge([CA_PATHS['caInfo'], CA_PATHS['logging'], "/tmp/phplog.txt"], caMemoryLogFiles());
	exec("zip -qlj ".escapeshellarg("$docroot/$file")." ".implode(" ", array_map("escapeshellarg", $files)));
	@unlink("/tmp/phplog.txt");

	postReturn(["zip" => "/$file"]);
}

/**
 * The ordered template IDs of every Home section, worked out in one pass over the feed.
 *
 * The result is saved in CA_PATHS['homeSectionIDs'] and used until the next feed
 * download, which deletes the whole tempFiles folder. The lists are only made again
 * without a download when a setting that hides apps changes. The same feed and settings
 * always give the same lists, so it does not matter which tab makes them.
 *
 * Nothing here may depend on what is installed, because that changes without a feed
 * download. See homeSectionInstalledFilter() for those checks.
 *
 * @param  array<int,array<string,mixed>>  $file  Application templates.
 * @return array<string,mixed> 'sections' holds the template IDs per section type. 'generation'
 *                             tells the lists of one feed and settings from any other.
 */
function appOfDay($file) {
	/* The generation says which feed and settings the lists are for. IDs mean something else
	   in another feed, and a request that still uses the old one can save its lists late. */
	$feed = $GLOBALS['templatesVersion'] ?? "";
	$generation = md5($feed."|".($GLOBALS['caSettings']['hideIncompatible'] ?? "")."|".($GLOBALS['caSettings']['hideDeprecated'] ?? ""));
	$saved = $feed === "" ? [] : readJsonFile(CA_PATHS['homeSectionIDs']);
	if ( ($saved['generation'] ?? "") === $generation ) return $saved;

	/* ID => the value the section is sorted by. */
	$keys = ["featured"=>[], "onlynew"=>[], "spotlight"=>[], "trending"=>[], "topperforming"=>[], "topPlugins"=>[]];
	$random = [];
	foreach ($file as $template) {
		$id = $template['ID'];
		if ( $template['Featured'] ?? false ) $keys['featured'][$id] = strtolower((string)$template['Featured']);
		if ( ! checkRandomApp($template) ) continue;

		/* Mixed up, but the same for every tab that makes the lists from this feed. */
		$random[$id] = md5("$feed|$id");
		if ( $template['FirstSeen'] > 1538357652 ) $keys['onlynew'][$id] = $template['FirstSeen'];
		if ( $template['RecommendedDate'] ?? false ) $keys['spotlight'][$id] = strtolower((string)$template['RecommendedDate']);
		if ( isset($template['PluginURL']) && ($template['previousMonthDownloads'] ?? 0) > 0 ) {
			$keys['topPlugins'][$id] = $template['previousMonthDownloads'];
		}

		if ( $template['PluginURL'] ?? false ) continue; // plugins have their own "Most Popular Plugins" home section
		if ( startsWith($template['Repository'],"ich777/steamcmd") ) continue; // because a ton of apps all use the same repo
		$downloads = $template['downloads'] ?? 0;
		if ( isset($template['trending']) && $downloads > 10000 && ( ! isset($template['trends']) || count($template['trends']) >= 3 ) ) {
			$keys['trending'][$id] = $template['topTrending'] ?? "";
		}
		if ( ($template['trending'] ?? false) && $downloads > 100000 && count($template['trends'] ?? []) >= 6 ) {
			$keys['topperforming'][$id] = $template['trending'];
		}
	}

	$sections = [];
	foreach ($keys as $type => $values) {
		arsort($values);
		$sections[$type] = array_keys($values);
	}
	/* Show a docker image once, as its highest placed app. */
	foreach (["trending","topperforming"] as $type) {
		$repos = [];
		foreach ($sections[$type] as $index => $id) {
			$repo = $file[$id]['Repository'];
			if ( isset($repos[$repo]) ) unset($sections[$type][$index]);
			$repos[$repo] = true;
		}
		$sections[$type] = array_values($sections[$type]);
	}

	asort($random, SORT_STRING);
	$sections['random'] = array_keys($random);

	$lists = ['generation'=>$generation, 'sections'=>$sections];
	if ( $feed !== "" ) writeJsonFile(CA_PATHS['homeSectionIDs'], $lists);
	return $lists;
}

/**
 * Remove the apps a Home section leaves out because of what is installed right now.
 *
 * @param  string                          $type  Section type.
 * @param  array<int,int|string>           $ids   The section's IDs from appOfDay().
 * @param  array<int,array<string,mixed>>  $file  Application templates.
 * @return array<int,int|string>
 */
function homeSectionInstalledFilter($type, $ids, $file) {
	if ( $type === "topPlugins" ) {
		// don't show patch within top installs on home page if it's already installed and featured is displayed
		if ( $GLOBALS['caSettings']['featuredDisable'] != "no" && ! is_file("/var/log/plugins/unraid.patch.plg") ) return $ids;
		return array_values(array_filter($ids, function($id) use ($file) {
			return ($file[$id]['Name'] ?? "") != "Unraid Patch";
		}));
	}
	if ( $type !== "featured" || ! $ids ) return $ids;

	$containers = caIsDockerRunning() ? getAllInfo() : [];
	$show = [];
	foreach ($ids as $id) {
		if ( ! isset($file[$id]) ) continue;
		$template = $file[$id];
		if ( $template['PluginURL'] ?? false ) {
			// Don't show it if the plugin is installed, unless it has an update or can only be uninstalled
			if ( is_file("/var/log/plugins/".basename($template['PluginURL'])) && ! checkPluginUpdate($template['PluginURL']) && ! ($template['UninstallOnly'] ?? false) ) continue;
		} else {
			// Don't show it if the container is installed
			$repository = $template['Repository'];
			$images = [$repository, "$repository:latest", str_replace(":latest","",$repository)];
			foreach ($containers as $testDocker) {
				if ( in_array($testDocker['Image'], $images) ) continue 2;
			}
		}
		$show[] = $id;
	}
	return $show;
}

/** Render a bounded slice of a saved Home cohort without searching or sorting again. */
function display_home_section() {
	$cache = appOfDay($GLOBALS['templates']);
	$section = getPost('section', '');
	$generation = getPost('generation', '');
	if (!is_string($section) || !is_string($generation) ||
		$generation !== $cache['generation'] || !isset($cache['sections'][$section])) {
		postReturn(['stale' => true]);
		return;
	}
	$ids = homeSectionInstalledFilter($section, $cache['sections'][$section], $GLOBALS['templates']);
	$offset = max(0, (int)getPost('offset', 0));
	$limit = max(1, min(12, (int)getPost('limit', 6)));
	$batch = array_slice($ids, $offset, $limit);
	$display = [];
	foreach ($batch as $id) {
		if (!isset($GLOBALS['templates'][$id])) {
			postReturn(['stale' => true]);
			return;
		}
		$spot = $GLOBALS['templates'][$id];
		$spot['NewApp'] = $section !== 'random';
		$spot['homeScreen'] = true;
		$display[] = $spot;
	}
	$GLOBALS['caSettings']['maxPerPage'] = $limit;
	postReturn([
		'display' => my_display_apps($display, 1, false, false, false, false),
		'offset' => $offset + count($batch),
		'total' => count($ids)
	]);
}

/**
 * Eligibility check for app-of-the-day candidates.
 *
 * Rejects CA itself, branch templates, non-displayable rows, blacklisted rows,
 * and (when configured) incompatible/deprecated rows. Reads $GLOBALS['caSettings'].
 *
 * @param  array<string,mixed>  $test  Candidate template.
 * @return bool True when the template may be shown on the home screen.
 */
function checkRandomApp($test) {

	if ( $test['Name'] == "Community Applications" )  return false;
	if ( $test['BranchName'] ?? false)                        return false;
	if ( ! $test['Displayable'] )                     return false;
	if ( ! $test['Compatible'] && $GLOBALS['caSettings']['hideIncompatible'] == "true" ) return false;
	if ( $test['Blacklist'] )                         return false;
	if ( $test['Deprecated'] && ( $GLOBALS['caSettings']['hideDeprecated'] == "true" ) ) return false;

	return true;
}
/**
 * Sort repositories: the favourites first, then those with a bio, then the rest.
 *
 * @param  array<int|string,array<string,mixed>> $repositories
 * @return array<int,array<string,mixed>>
 */
function caSortRepositories(array $repositories): array {
	$favourites = caFavouriteRepos();
	$groups = [[], [], []];
	foreach ($repositories as $repository) {
		if ( in_array($repository['RepoName'] ?? null, $favourites, true) )
			$groups[0][] = $repository;
		else
			$groups[empty($repository['bio']) ? 2 : 1][] = $repository;
	}
	foreach ($groups as &$group) mySort($group);
	unset($group);
	return array_merge(...$groups);
}

/**
 * Sort the repositories that are on screen again.
 *
 * @return void
 */
function caSortDisplayedRepositories(): void {
	if ( ! is_file(CA_PATHS['repositoriesDisplayed']) ) return;
	$displayed = readJsonFile(CA_PATHS['repositoriesDisplayed']);
	$displayed['community'] = caSortRepositories($displayed['community'] ?? []);
	writeJsonFile(CA_PATHS['repositoriesDisplayed'],$displayed);
}

/**
 * Build the Repositories view dataset and write it to the per-tab cache file.
 *
 * Reads the current displayed-templates JSON, deduplicates per repo, orders them
 * with caSortRepositories(), and writes CA_PATHS['repositoriesDisplayed'].
 * Reads $GLOBALS['caSettings'].
 *
 * @return bool True when no name matched the text, so everything was searched.
 */
function displayRepositories($filter = "") {

	$repositories = readJsonFile(CA_PATHS['repositoryList']);
	$allResults = false;
	if ( is_file(CA_PATHS['community-templates-allSearchResults']) ) {
		$temp = readJsonFile(CA_PATHS['community-templates-allSearchResults']);
		$templates = $temp['community'] ?? [];
	} else {
		$temp = readJsonFile(CA_PATHS['community-templates-displayed']);
		$templates = $temp['community'] ?? [];
	}

	// The last search does not count when its text was cleared
	if ( caStartupDisplayed() || ( ! $filter && is_file(CA_PATHS['community-templates-allSearchResults']) ) ) {
		$templates = $GLOBALS['templates'] ?? [];
	}

	// The last search or category can be for other text than what is in the search box now
	if ( $filter && ($temp['filter'] ?? null) !== $filter ) {
		$searchResults = [];
		$displayFlags = ['displayDeprecated' => false, 'displayIncompatible' => false, 'displayPrivates' => false];
		/* The same as a search: names first, and everything when no name matches. */
		foreach ([false, true] as $allResults) {
			foreach ($GLOBALS['templates'] ?? [] as $template) {
				if ( ! GetContentHelpers::shouldSkipTemplate($template,$displayFlags) )
					GetContentHelpers::handleFilteredTemplate($template,$filter,$searchResults,$allResults);
			}
			if ( $searchResults ) break;
		}
		$templates = array_merge(...array_values($searchResults));
	}

	if ( ! is_array($templates) ) {
		$templates = [];
	}

	$allRepos = [];

	$prepareRepository = function ($repository, $repoName) {
		$repository['RepositoryTemplate'] = true;
		$repository['RepoName'] = $repoName;
		$repository['SortName'] = $repoName;
		$repository['previousMonthDownloads'] = (int)($repository['downloads'] ?? 0);

		return addMissingVars($repository);
	};

	foreach ($templates as $template) {
		if ( $template['Blacklist'] ) continue;
		if ( $template['Deprecated'] && $GLOBALS['caSettings']['hideDeprecated'] == "true" ) continue;
		if ( ! $template['Compatible'] && $GLOBALS['caSettings']['hideIncompatible'] == "true" ) continue;

		$repoName = $template['RepoName'] ?? null;
		if ( ! $repoName || ! isset($repositories[$repoName]) ) continue;

		$allRepos[$repoName] = $prepareRepository($repositories[$repoName], $repoName);
	}

	$displayed = ['community' => caSortRepositories($allRepos)];
	writeJsonFile(CA_PATHS['repositoriesDisplayed'],$displayed);

	return $allResults;
}



/**
 * Build the main Apps grid for the current category/filter and return the HTML.
 *
 * Reads POST keys (filter, category, newApp, mobileDevice, homeSection,
 * startupDisplay, maxPerPage), dispatches into GetContentHelpers for filtering /
 * special-category handling, writes the per-tab displayed JSON, and calls
 * postReturn() with rendered HTML.
 *
 * @return void
 */
function get_content() {

	require_once __DIR__ . '/get_content_helpers.php';

	$filter       = trim(preg_replace('/\s+/'," ",(string)getPost("filter","")));
	$categoryRaw  = getPost("category",false);
	$newApp       = filter_var(getPost("newApp",false),FILTER_VALIDATE_BOOLEAN);
	$mobileDevice = filter_var(getPost("mobileDevice",false),FILTER_VALIDATE_BOOLEAN);
	/* Show More of a Home row, such as Recently Added, is one list in the order of that row. */
	$homeSection  = filter_var(getPost("homeSection",false),FILTER_VALIDATE_BOOLEAN);

	// If the templates cache is missing/empty, show the existing bottom banner and reload.
	clearstatcache();
	if ( !is_file(CA_PATHS['community-templates-info']) || empty($GLOBALS['templates']) ) {
		postReturn([
			'script' => "caShowFatalReloadBanner(tr('An error occurred. Click anywhere to reload the page.'));"
		]);
		return;
	}

	if ( $mobileDevice ) {
		$GLOBALS['caSettings']['maxPerPage'] = 6;
	}
	$GLOBALS['caSettings']['startup'] = getPost("startupDisplay",false);
	@unlink(CA_PATHS['repositoriesDisplayed']);
	@unlink(CA_PATHS['dockerSearchActive']);

	$categoryContext = GetContentHelpers::resolveCategoryContext($categoryRaw);

	if ($categoryContext['action'] === 'homeRandom' && !$filter) {
		$display = GetContentHelpers::randomHomeTemplates($GLOBALS['templates']);
		@unlink(CA_PATHS['startupDisplayed']);
		changeMax(getPost('maxPerPage', $GLOBALS['caSettings']['maxPerPage']));
		GetContentHelpers::cacheDisplayApplications(false, false, ['community' => $display]);
		postReturn(['display_data' => display_apps(1, false, false, true)]);
		return;
	}

	if ( $categoryContext['action'] === 'repos' ) {
			if ( displayRepositories($filter) ) $o['allResults'] = true; // writes repositoriesDisplayed cache
			$o['display_data'] = display_apps(1, false, false, true);
			postReturn($o);
		return;
	}

	if ( $categoryContext['action'] === 'duplicates' ) {
		/* Defense in depth — the menu item is hidden when these conditions
		   aren't met, but a hand-crafted POST shouldn't be able to enumerate
		   the duplicates dataset either. */
		if (!caIsAdmin()) {
			postReturn(["error"=>tr("Not authorized")]);
			return;
		}
		$duplicates = caFindDuplicateTemplates($GLOBALS['templates'], null);
		$displayApplications = ['community' => $duplicates];
		/* Mirror the cleanup getRepoDuplicates() does — without it the
		   startup-mode flag can leak past the duplicates view into the
		   next category navigation and incorrectly re-trigger the home
		   startup display. */
		@unlink(CA_PATHS['startupDisplayed']);
		writeJsonFile(CA_PATHS['community-templates-displayed'], $displayApplications);
		@unlink(CA_PATHS['community-templates-allSearchResults']);
		@unlink(CA_PATHS['community-templates-catSearchResults']);
		$o['display_data'] = display_apps(1, false, false, true);
		postReturn($o);
		return;
	}

	$categoryRegex = $categoryContext['categoryRegex'];
	$displayFlags = [
		'displayBlacklisted'  => $categoryContext['displayBlacklisted'],
		'displayDeprecated'   => $categoryContext['displayDeprecated'],
		'displayIncompatible' => $categoryContext['displayIncompatible'],
		'displayPrivates'     => $categoryContext['displayPrivates']
	];
	$noInstallComment = $categoryContext['noInstallComment'];

	$file = &$GLOBALS['templates'];

	if ( empty($file)) {
		postReturn([
			'script' => "caShowFatalReloadBanner(tr('An error occurred. Click anywhere to reload the page.'));"
		]);
		return;
	}

	if ( ! $filter && $categoryRegex === "/NONE/i" ) {
		if ( GetContentHelpers::handleHomeStartupDisplay($file) ) {
			return;
		}
	} else {
		@unlink(CA_PATHS['startupDisplayed']);
	}

	changeMax(getPost("maxPerPage",$GLOBALS['caSettings']['maxPerPage']));

	/* A search only looks at names, authors and repositories. All Results looks at everything. */
	$allResults = getPost("searchAllResults","") === "yes";
	$askedForAll = $allResults;
	$foundElsewhere = false; // A name in another category matches
	$moreResults = false; // All Results would find apps that this search does not
	/* All Results searches every app, so a category says nothing about it. */
	$wholeSearch = $filter && ! $categoryRegex && ! array_filter($displayFlags);

	$displayApplications = [];
	$display  = [];
	$searchResults = [];

	do {
		foreach ($file as $template) {
			$template['NoInstall'] = $noInstallComment;

			if ( GetContentHelpers::handleSpecialTemplateDisplays($template, $display, $displayFlags) ) {
				continue;
			}

			if ( GetContentHelpers::shouldSkipTemplate($template, $displayFlags) ) {
				continue;
			}

			if ( $categoryRegex && ! preg_match($categoryRegex,$template['Category']) ) {
				if ( $filter && ! $allResults && ! $foundElsewhere ) {
					$unused = [];
					$foundElsewhere = GetContentHelpers::handleFilteredTemplate($template,$filter,$unused);
				}
				continue;
			}
			if ( $categoryRegex === "/spotlight:/i" ) {
				$template['class'] = "ca_appTemplate";
			}

			if ( ($template['Plugin']??null) && file_exists("/var/log/plugins/".basename($template['PluginURL'])) ) {
				$template['InstallPath'] = $template['PluginURL'];
			}

			$template['NewApp'] = $newApp;

			if ( $filter ) {
				$found = GetContentHelpers::handleFilteredTemplate($template,$filter,$searchResults,$allResults);
				/* One is enough to know, so stop looking after the first. */
				if ( $wholeSearch && ! $found && ! $allResults && ! $moreResults ) {
					$unused = [];
					$moreResults = GetContentHelpers::handleFilteredTemplate($template,$filter,$unused,true);
				}
				continue;
			}

			$display[] = $template;
		}

		/* No name matches, so look at everything instead. A category does this when the search of all apps does. */
		$searchAgain = ! $allResults && ! $searchResults && ($moreResults || ($filter && $categoryRegex && ! $foundElsewhere));
		if ( $searchAgain ) $allResults = true;
	} while ( $searchAgain );

	if ( $filter ) {
		GetContentHelpers::sortSearchResultsBuckets($searchResults, $filter);
		$merged = GetContentHelpers::mergeSearchResults($searchResults);
		$displayApplications['community']      = $merged['community'];
		$displayApplications['searchSections'] = $merged['searchSections'];
		$displayApplications['filter']         = $filter;   // stored so a later sort change can re-sort each section faithfully
	} elseif ( $categoryRegex && ! $homeSection ) {
		$sections = ['nameHit' => $display];
		unset($display);
		GetContentHelpers::sortSearchResultsBuckets($sections, "");
		$displayApplications = GetContentHelpers::mergeSearchResults($sections);
	} else {
		/* All Apps, Show More of a Home row, and the private, deprecated and similar lists are one list. */
		mySort($display);
		$displayApplications['community'] = $display;
	}

	GetContentHelpers::cacheDisplayApplications($categoryRegex, $filter, $displayApplications);

	$o['display_data'] = display_apps(1, false, false, true);
	if ( $wholeSearch || $allResults !== $askedForAll ) {
		$o['allResults'] = $allResults;
		$o['moreResults'] = $moreResults;
	}

	postReturn($o);
}

/**
 * Complete a pending force-update if templates are ready; otherwise run force_update.
 *
 * @return void
 */
function force_update_skip() {
	clearstatcache();
	if ( ! is_file(CA_PATHS['gettingTemplates']) && is_file(CA_PATHS['community-templates-info']) ) {
		/* Tab is exiting with the slim cache it walked in expecting. If
		   another tab's DownloadApplicationFeed wiped the registry while
		   this request was in flight (or between the tab's registerTab
		   and this call), the marker is gone — re-register here so a
		   subsequent caFeedCheck doesn't false-positive as stale. */
		ensureTabRegistered();
		postReturn(['status' => "ok"]);
		return;
	}
	force_update();
}
/**
 * Force a refresh of the application feed and rebuild local templates.
 *
 * Coordinates with the gettingTemplates lock so only one updater runs at a
 * time; waits for the existing run when present. Otherwise downloads metadata,
 * rebuilds the feed when stale, runs moderation, and posts an "ok" response.
 *
 * Side effects: touches/unlinks the gettingTemplates/haveTemplates lock files,
 * writes globals, calls postReturn().
 *
 * @return void
 */
function force_update() {
	require_once __DIR__ . '/force_update_helpers.php';
	$result = caWithFeedLock(function () {
		// Reload after waiting: request-local globals may predate the last writer.
		unset($GLOBALS['templates']);
		@touch(CA_PATHS['gettingTemplates']);
		$GLOBALS['caOwnsTemplateLock'] = true;
		try {
			force_update_locked();
			return true;
		} finally {
			@unlink(CA_PATHS['gettingTemplates']);
			$GLOBALS['caOwnsTemplateLock'] = false;
		}
	});
	if ($result === false) {
		// Another writer still owns the cache. Never run failure cleanup here.
		postReturn(['status' => 'busy', 'data' => "<div class='ca_center'>".tr("Applications are still refreshing. Please try again shortly.")."</div>"]);
	}
}

function force_update_locked() {
	getGlobals();

	$lastUpdatedOld = readJsonFile(CA_PATHS['lastUpdated-old']);
	debug("old feed timestamp: ".($lastUpdatedOld['last_updated_timestamp'] ?? ""));

	$latestUpdate = ForceUpdateHelpers::fetchLatestUpdateMetadata();

	/* A failed last-updated probe (temporary internet blip, or a 404) comes
	   back as INF. That must NOT wipe an existing, good /tmp feed cache — a
	   momentary probe failure is not evidence the feed changed. Only reset
	   when the probe returned a real timestamp that differs from the cached
	   one. When there is no cache, templatesAvailable() below is false and we
	   download regardless, so a failed probe still recovers from a cold start. */
	$probeSucceeded = is_finite((float)($latestUpdate['last_updated_timestamp'] ?? INF));

	if (getPost("forceFeedRefresh", "false") === "true"
		|| ($probeSucceeded && ForceUpdateHelpers::shouldRefreshTemplates($latestUpdate, $lastUpdatedOld))) {
		ForceUpdateHelpers::resetTemplatesCache();
	}

	/* Track whether THIS invocation actually pulled a fresh feed. */
	$freshlyDownloaded = false;
	if (!ForceUpdateHelpers::templatesAvailable()) {
		if (!DownloadApplicationFeed()) {
			@unlink(CA_PATHS['haveTemplates']);
			postReturn(ForceUpdateHelpers::buildDownloadFailureResponse());
			return;
		}
		$freshlyDownloaded = true;
	}
	$script = ForceUpdateHelpers::buildUpdateScript();

	/* Only moderate + write back when we actually downloaded a fresh feed.
	   On a no-download cycle the cache already on disk is the output of
	   the last download's moderation pass — re-running moderateTemplates +
	   writeGlobals would write identical bytes back, and only fires the
	   cross-tab "feed updated" banner unnecessarily. The one input that
	   could legitimately change moderation results between cycles without
	   a download is the Unraid version (Compatible / Deprecated / Featured
	   flags depend on it), and an OS-version change requires a reboot —
	   which wipes /tmp, including the templates cache, so the next
	   force_update reaches DownloadApplicationFeed and rebuilds anyway.
	   The full cache is filled in by hydrateFullFeedWork separately. */
	if ($freshlyDownloaded) {
		moderateTemplates();
		writeGlobals($GLOBALS['templates']);
	}
	/* Re-register the calling tab. If this invocation triggered
	   DownloadApplicationFeed, the wipe took the marker with it and we
	   need to restore it. If this was a no-download cycle, the marker
	   either still exists from registerTab (re-touch is a no-op) or
	   was wiped by ANOTHER tab's concurrent download since registerTab
	   — in which case this tab is now in sync with that fresh feed
	   (templates were just re-read from the post-download cache) and
	   should be re-registered. Either way, idempotent. */
	ensureTabRegistered();
	postReturn(['status' => "ok", 'script' => $script]);
}



/**
 * Render a single page of the displayed-templates JSON for the Apps grid.
 *
 * Reads POST pageNumber/maxPerPage/startup/selected and delegates to
 * display_apps(). When no displayed cache exists the response is a fatal
 * "reload" banner.
 *
 * @return void
 */
function display_content() {


	$pageNumber = max(1, (int)getPost("pageNumber","1"));

	changeMax(getPost("maxPerPage",$GLOBALS['caSettings']['maxPerPage']));
	$startup = getPost("startup",false);
	$selectedApps = json_decode((string)getPost("selected",""),true);
	$o['display'] = "";
	clearstatcache();
	if ( !file_exists(CA_PATHS['community-templates-displayed']) && !file_exists(CA_PATHS['repositoriesDisplayed']) ) {
		postReturn([
			'script' => "caShowFatalReloadBanner(tr('An error occurred. Click anywhere to reload the page.'));"
		]);
		return;
	}

	$o['display_data'] = display_apps($pageNumber,$selectedApps,$startup,true);

	postReturn($o);
}

/**
 * Mark the first-run installation warning as accepted.
 *
 * Writes the acceptance flag file, clears the NoInstalls setting, and persists
 * caSettings via write_ini_file().
 *
 * @return void
 */
function dismiss_warning() {

	$contents = "warning dismissed";
	ca_file_put_contents(CA_PATHS['warningAccepted'],$contents);
	unset($GLOBALS['caSettings']['NoInstalls']);
	write_ini_file(CA_PATHS['pluginSettings'],$GLOBALS['caSettings']);
	postReturn(['status'=>"warning dismissed"]);
}

/**
 * Keep the out of memory warning closed until the next feed update, which deletes
 * tempFiles. The raised limit is saved in the file, so that running out of memory again
 * shows the warning again. The page posts the limit it shows, because another tab may
 * have raised it since.
 *
 * @return void
 */
function closeMemoryWarning() {
	$limit = caReadMemoryOverride()['newLimit'] ?? 0;
	$saved = $limit && getPost('limit','') === (string)$limit && ca_file_put_contents(CA_PATHS['memoryWarningClosed'],$limit) !== false;
	postReturn(['ok' => $saved]);
}

/**
 * Build the Installed Apps / Previously Installed Apps / Action Centre listing.
 *
 * Aggregates Docker and plugin sections through PreviousAppsHelpers, writes
 * the per-tab displayed JSON, and either returns whether any rows were emitted
 * (Action Centre mode) or calls postReturn() with the action centre badge count.
 * Orphaned Docker images also count as rows for the Action Centre. The page asks for
 * their list on its own, with getOrphanedImages.
 *
 * @param  bool  $enableActionCentre  When true, only return whether rows exist; do not echo.
 * @return bool|void Returns bool in Action Centre mode, otherwise void.
 */
function previous_apps($enableActionCentre=false) {

	require_once __DIR__ . '/previous_apps_helpers.php';
	require_once __DIR__ . '/orphaned_images.php';

	changeMax(getPost("maxPerPage",$GLOBALS['caSettings']['maxPerPage']));

	$context = PreviousAppsHelpers::resolvePreviousAppsContext($enableActionCentre);
	$installed = $context['installed'];
	$filter = $context['filter'];

	$info = getAllInfo(true);

	$file = &$GLOBALS['templates'];
	$extraBlacklist = readJsonFile(CA_PATHS['extraBlacklist']) ?: [];
	$extraDeprecated = readJsonFile(CA_PATHS['extraDeprecated']) ?: [];
	$displayed = [];
	$updateCount = 0;

	$dockerRunning = caIsDockerRunning();
	$dockerUpdateStatus = PreviousAppsHelpers::loadDockerUpdateStatus($dockerRunning);

	$displayed = array_merge(
		$displayed,
		PreviousAppsHelpers::collectDockerApplications($dockerRunning, $installed, $filter, $info, $updateCount, $file, $extraBlacklist, $extraDeprecated, $dockerUpdateStatus)
	);

	$displayed = array_merge(
		$displayed,
		PreviousAppsHelpers::collectPluginApplications($installed, $filter, $file, $updateCount)
	);

	if ( $enableActionCentre ) {
		return ! empty($displayed) || OrphanedImages::needAction();
	}

	if ( isset($displayed) && is_array($displayed) ) {
		mySort($displayed);
	}
	$displayedApplications['community'] = $displayed;
	writeJsonFile(CA_PATHS['community-templates-displayed'],$displayedApplications);
	if ( $installed == "action" && empty($displayed) && ! OrphanedImages::needAction() ) {
		postReturn(['status'=>"ok",'goHome'=>true]);
	} else {
		postReturn(['status'=>"ok",'updateCount'=>$updateCount]);
	}
}

/**
 * Return the per-submenu counts used to enable/disable the Installed Apps and
 * Previous Apps submenu items without rerendering result pages.
 *
 * @return void
 */
function installedAndPreviousCounts() {
	require_once __DIR__ . '/previous_apps_helpers.php';
	postReturn(['status'=>"ok", 'counts'=>PreviousAppsHelpers::installedAndPreviousCounts()]);
}

/**
 * Delete the user template/plugin file behind a Previously Installed row.
 *
 * Reads POST['application'], validates it resolves under /boot/config and is
 * either an xml or plg file, then unlinks. Calls postReturn().
 *
 * @return void
 */
function remove_application() {
	$application = realpath(getPost("application",""));
	if ( ! (strpos($application,"/boot/config") === false) ) {
		if ( pathinfo($application,PATHINFO_EXTENSION) == "xml" || pathinfo($application,PATHINFO_EXTENSION) == "plg" )
			@unlink($application);
	}
	caDropInfoCache();
	postReturn(['status'=>"ok"]);
}

/**
 * After a plugin install/update, refresh UpdateAvailable on the displayed list.
 *
 * Reads POST['filename'], walks the cached community-templates-displayed JSON,
 * re-runs checkPluginUpdate() for the matching plugin and persists the cache.
 *
 * @return void
 */
function updatePLGstatus() {

	$filename = getPost("filename","");
	$displayed = readJsonFile(CA_PATHS['community-templates-displayed']);
	$superCategories = array_keys($displayed);
	foreach ($superCategories as $category) {
		foreach ($displayed[$category] as $template) {
			if ( strpos($template['PluginURL'] ?? "",$filename) )
				$template['UpdateAvailable'] = checkPluginUpdate($filename);

			$newDisplayed[$category][] = $template;
		}
	}
	writeJsonFile(CA_PATHS['community-templates-displayed'],$newDisplayed);
	postReturn(['status'=>"ok"]);
}

/**
 * Stop and remove a Docker container plus its image; prune dangling volumes.
 *
 * Reads POST['application'] (path to user template XML), extracts the
 * container Name from it, calls into the global $DockerClient to stop/remove,
 * shells out to `docker volume prune`, refreshes the running-info cache via
 * getAllInfo(true), and posts a status reply.
 *
 * @return void
 */
function uninstall_docker() {
	global $DockerClient;

	$application = getPost("application","");

# get the name of the container / image
	$doc = new DOMDocument();
	$doc->load($application);
	$containerName  = stripslashes($doc->getElementsByTagName( "Name" )->item(0)->nodeValue);

	$dockerRunning = $DockerClient->getDockerContainers();
	$container = caContainerByName(is_array($dockerRunning) ? $dockerRunning : [], (string)$containerName);
	if ( $container === null ) {
		postReturn(["error"=>"Container $containerName is not installed"]);
		return;
	}

	if ( $container['Running'] )
		myStopContainer($container['Id']);

	$DockerClient->removeContainer($containerName,$container['Id']);
	$DockerClient->removeImage($container['ImageId']);
	exec("/usr/bin/docker volume prune");
	caDropInfoCache();
	postReturn(['status'=>"Uninstalled"]);
}

/**
 * Toggle the pinned state of an application.
 *
 * Reads POST['repository'] and POST['name'], updates the pinned list in
 * CA_PATHS['pinnedV2'], and returns whether any apps remain pinned.
 *
 * @return void
 */
function pinApp() {

	$repository = getPost("repository","oops");
	$name = getPost("name","oops");
	$pinnedApps = is_array($p = readJsonFile(CA_PATHS['pinnedV2'])) ? $p : [];
	$pinnedApps = array_filter($pinnedApps);
	$key = caPinKey($repository, $name);
	if ( isset(caPinnedApps()[$key]) ) {
		/* It may be saved with or without :latest, or both. */
		$pinnedApps = array_filter($pinnedApps, fn($pinned) => ! is_string($pinned) || caPinKey(...(explode("&", $pinned, 2) + ["", ""])) !== $key);
	} else {
		$pinnedApps["$repository&$name"] = "$repository&$name";
	}
	writeJsonFile(CA_PATHS['pinnedV2'],$pinnedApps);
	postReturn(['status' => in_array(true,$pinnedApps)]);
}

/**
 * Return whether the user has any pinned apps (drives the menu visibility).
 *
 * @return void
 */
function areAppsPinned() {

	postReturn(['status' => in_array(true, is_array($p = readJsonFile(CA_PATHS['pinnedV2'])) ? $p : [])]);
}

/**
 * Return whether any CA file differs from the release, going by ca.md5.
 *
 * @return void
 */
function checkModifiedCode() {
	global $docroot;

	exec("cd ".escapeshellarg("$docroot/plugins/community.applications")." && md5sum -c ca.md5 >/dev/null 2>&1",$output,$md5Error);
	postReturn(['modified' => $md5Error !== 0]);
}

/**
 * Render the Pinned Apps grid for the user.
 *
 * Resolves the pinned list (CA_PATHS['pinnedV2']) into concrete templates via
 * PinnedAppsHelpers::findPinnedTemplate(), clears search-result caches, writes
 * the displayed JSON, and calls postReturn() with the page script.
 *
 * @return void
 */
function pinnedApps() {

	require_once __DIR__ . '/pinned_apps_helpers.php';

	$pinnedApps = caPinnedApps();
	debug("pinned apps memory usage before: ".round(memory_get_usage()/1048576,2)." MB");
	$templates = &$GLOBALS['templates'];
	debug("pinned apps memory usage after: ".round(memory_get_usage()/1048576,2)." MB");

	PinnedAppsHelpers::clearPinnedCacheFiles([
		'community-templates-allSearchResults',
		'community-templates-catSearchResults',
		'repositoriesDisplayed',
		'startupDisplayed',
		'dockerSearchActive'
	]);

	$displayed = [];
	$hideIncompatible = ($GLOBALS['caSettings']['hideIncompatible'] ?? "false") === "true";
	$hideDeprecated = ($GLOBALS['caSettings']['hideDeprecated'] ?? "false") === "true";

	foreach ($pinnedApps as $pinned) {
		$template = PinnedAppsHelpers::findPinnedTemplate($templates, $pinned, $hideIncompatible, $hideDeprecated);
		if ($template !== null) {
			$displayed[] = $template;
		}
	}

	mySort($displayed);
	if (empty($displayed)) {
		$script = "$('.caPinnedMenu').addClass('caMenuDisabled').removeClass('caMenuEnabled');";
	}

	$displayedApplications = [
		'community' => $displayed,
		'pinnedFlag' => true
	];

	writeJsonFile(CA_PATHS['community-templates-displayed'], $displayedApplications);
	postReturn(["status" => "ok", "script" => $script ?? ""]);
}

/**
 * Store the apps of every favourite repository as the list to display.
 *
 * @return void
 */
function favouriteApps() {

	require_once __DIR__ . '/get_content_helpers.php';
	require_once __DIR__ . '/pinned_apps_helpers.php';

	PinnedAppsHelpers::clearPinnedCacheFiles([
		'community-templates-allSearchResults',
		'community-templates-catSearchResults',
		'repositoriesDisplayed',
		'startupDisplayed',
		'dockerSearchActive'
	]);

	$favourites = caFavouriteRepos();
	$displayFlags = ['displayDeprecated' => false, 'displayIncompatible' => false, 'displayPrivates' => false];
	$displayed = [];
	foreach ($GLOBALS['templates'] as $template) {
		if ( ! in_array($template['RepoName'] ?? null, $favourites, true) ) continue;
		if ( GetContentHelpers::shouldSkipTemplate($template, $displayFlags) ) continue;
		if ( ($template['Plugin'] ?? false) && file_exists("/var/log/plugins/".basename($template['PluginURL'])) ) {
			$template['InstallPath'] = $template['PluginURL'];
		}
		$displayed[] = $template;
	}
	mySort($displayed);

	if (empty($displayed)) {
		$script = "$('.favouriteRepo').addClass('caMenuDisabled').removeClass('caMenuEnabled');";
	}

	$displayedApplications = ['community' => $displayed];
	writeJsonFile(CA_PATHS['community-templates-displayed'], $displayedApplications);
	postReturn(["status" => "ok", "script" => $script ?? ""]);
}

/**
 * Render the branch-tag picker rows for an app with multiple Tag branches.
 *
 * Reads POST['leadTemplate'] and POST['rename']; returns HTML via formatTags()
 * and postReturn().
 *
 * @return void
 */
function displayTags() {
	$leadTemplate = getPost("leadTemplate","oops");
	$rename = getPost("rename","false");
	postReturn(['tags'=>formatTags($leadTemplate,$rename)]);
}

/**
 * Compute and return the appfeed statistics shown in the Statistics popup.
 *
 * Downloads the statistics JSON on first call, walks the in-memory templates
 * to tally plugin/docker/private/blacklist/etc. counts, and renders feed
 * timestamp + current server. Calls postReturn().
 *
 * @return void
 */
function statistics() {

	if ( ! is_file(CA_PATHS['statistics']) )
		$statistics = download_json(CA_PATHS['statisticsURL'],CA_PATHS['statistics']);
	else
		$statistics = readJsonFile(CA_PATHS['statistics']);

	$repositories = readJsonFile(CA_PATHS['repositoryList']);
	$templates = &$GLOBALS['templates'];
	pluginDupe();
	$invalidXML = readJsonFile(CA_PATHS['invalidXML_txt']);
	$statistics['blacklist'] = $statistics['plugin'] = $statistics['docker'] = $statistics['private'] = $statistics['totalDeprecated'] = $statistics['totalIncompatible'] = $statistics['official'] = $statistics['invalidXML'] = 0;

	foreach ($templates as $template) {
		if ( ($template['Deprecated']??false) && ! ($template['Blacklist']??false) && ! ($template['BranchID']??false)) $statistics['totalDeprecated']++;

		if ( ! ($template['Compatible']??false) ) $statistics['totalIncompatible']++;

		if ( $template['Blacklist']??false ) $statistics['blacklist']++;

		if ( ($template['Private']??false) && ! ($template['Blacklist']??false)) {
			if ( ! ($GLOBALS['caSettings']['hideDeprecated'] == 'true' && ($template['Deprecated']??false)) ) {
				$statistics['private']++;
				continue;
			}
		}

		if ( ($template['Official']??false) && ! ($template['Blacklist']??false) )
			$statistics['official']++;

		if ( ! ($template['PluginURL']??false) && ! ($template['Repository']??false) )
			$statistics['invalidXML']++;
		else {
			if ( $template['PluginURL'] ?? false)
				$statistics['plugin']++;
			else {
				if ( $template['BranchID'] ?? false) {
					continue;
				} else {
					$statistics['docker']++;
				}
			}
		}
	}
	$statistics['totalApplications'] = $statistics['plugin']+$statistics['docker'];
	if ( $statistics['fixedTemplates'] )
		writeJsonFile(CA_PATHS['fixedTemplates_txt'],$statistics['fixedTemplates']);
	else
		@unlink(CA_PATHS['fixedTemplates_txt']);

	$appFeedTime = is_file(CA_PATHS['lastUpdated-old']) ? readJsonFile(CA_PATHS['lastUpdated-old']) : ['last_updated_timestamp' => 1];
	$updateTime = tr(date("F",$appFeedTime['last_updated_timestamp']),0).date(" d, Y @ g:i a",$appFeedTime['last_updated_timestamp']);
	$defaultArray = ['caFixed' => 0,'totalApplications' => 0, 'repository' => 0, 'docker' => 0, 'plugin' => 0, 'invalidXML' => 0, 'blacklist' => 0, 'totalIncompatible' =>0, 'totalDeprecated' => 0, 'totalModeration' => 0, 'private' => 0, 'NoSupport' => 0];

	$statistics = array_merge($defaultArray,$statistics);

	foreach ($statistics as &$stat) {
		if ( ! $stat ) $stat = "0";
	}

	$currentServer = (string)@file_get_contents(CA_PATHS['currentServer']);

	$statistics['invalidXML'] = @count($invalidXML) ?: tr("unknown");
	$statistics['repositories'] = @count($repositories) ?: tr("unknown");
	$statistics['updateTime'] = $updateTime;
	$statistics['currentServer'] = tr($currentServer);

	/* Dev/admin-only diagnostic: include the requesting tab's session id
	   so the statistics popup can display it. Normal users get no tabId
	   field in the response and the row in the template stays hidden. */
	if (caIsAdmin()) {
		$statistics['tabId'] = (string)($_POST['tabId'] ?? '');
	}

	postReturn(['statistics'=>$statistics]);
}

/**
 * Return the autocomplete suggestion list for the search box.
 *
 * The list is made once per feed and saved in CA_PATHS['autoComplete'], which the next
 * feed download deletes with the rest of tempFiles. It is also made again when a setting
 * that hides apps changes, or when the translated category names do. The templates are
 * only loaded when the list has to be made.
 *
 * @return void
 */
function populateAutoComplete() {

	require_once __DIR__ . '/populate_autocomplete_helpers.php';

	$autoComplete = PopulateAutoCompleteHelpers::buildBaseSuggestions();
	$madeFrom = md5(serialize([
		$GLOBALS['caSettings']['hideDeprecated'] ?? "",
		$GLOBALS['caSettings']['hideIncompatible'] ?? "",
		$autoComplete, tr("language"), tr("Language")
	]));
	$feed = caTemplatesVersion();
	$saved = $feed === "" ? [] : readJsonFile(CA_PATHS['autoComplete']);
	if ( ($saved['feed'] ?? "") === $feed && ($saved['madeFrom'] ?? "") === $madeFrom ) {
		postReturn(['autocomplete'=>$saved['suggestions']]);
		return;
	}

	/* getGlobals() reads the settings again. Keep the ones that $madeFrom was made from. */
	$settings = $GLOBALS['caSettings'];
	getGlobals();
	$GLOBALS['caSettings'] = $settings;
	$templates = PopulateAutoCompleteHelpers::waitForTemplates();
	$autoComplete = PopulateAutoCompleteHelpers::addTemplateSuggestions($templates, $autoComplete);
	$autoComplete[tr("language")] = tr("Language");
	$suggestions = PopulateAutoCompleteHelpers::finalizeSuggestions($autoComplete);

	$feed = $GLOBALS['templatesVersion'] ?? "";
	if ( $templates && $feed !== "" ) {
		$list = ['feed'=>$feed, 'madeFrom'=>$madeFrom, 'suggestions'=>$suggestions];
		writeJsonFile(CA_PATHS['autoComplete'], $list);
	}
	postReturn(['autocomplete'=>$suggestions]);
}

/**
 * Return the rendered CA plugin changelog (HTML markdown) for the About dialog.
 *
 * @return void
 */
function caChangeLog() {
	/* Doesn't go through caRequireSkin (no rendered HTML), so pull Markdown.php
	   in locally. require_once dedupes by path so this is a no-op if any other
	   handler in the same request already loaded it. */
	global $docroot;
	require_once "$docroot/webGui/include/Markdown.php";
	postReturn(["changelog"=>Markdown(ca_plugin("changes","/var/log/plugins/community.applications.plg"))."<br><br>"]);
}

/**
 * Render the category-menu <ul> markup for the sidebar.
 *
 * Reads CA_PATHS['categoryList'], translates descriptions, sorts alphabetically
 * by the translated string, builds nested <ul> for sub-categories, and appends
 * a "PRIVATE" entry when any private template is present. Calls postReturn().
 *
 * @return void
 */
function get_categories() {
	global $sortOrder;

	$categories = readJsonFile(CA_PATHS['categoryList']);
	if ( ! is_array($categories) || empty($categories) ) {
		$cat = "<ul><li>Category list N/A</li></ul>";
		postReturn(['categories'=>$cat]);
		return;
	} else {
		$categories[] = ["Des"=>"Language","Cat"=>"Language:"];

		foreach ($categories as $category) {
			$category['Des'] = tr($category['Des']);
			if ( isset($category['Sub']) && is_array($category['Sub']) ) {
				unset($subCat);
				foreach ($category['Sub'] as $subcategory) {
					$subcategory['Des'] = tr($subcategory['Des']);
					$subCat[] = $subcategory;
				}
				$category['Sub'] = $subCat;
			}
			$newCat[] = $category;
		}
		$sortOrder['sortBy'] = "Des";
		$sortOrder['sortDir'] = "Up";
		mySort($newCat); // Sort it alphabetically according to the language.  May not work right in non-roman charsets

		$cat = "<ul class='caMenu'>";
		foreach ($newCat as $category) {
			$cat .= "<li class='categoryMenu caMenuItem nonDockerSearch' data-category='{$category['Cat']}'>".$category['Des']."</li>";
			if (isset($category['Sub']) && is_array($category['Sub'])) {
				/* Same nested <li class='subCategory'><ul><li>...</li></ul></li>
				   shape used in skin.html for Installed Apps / Previous Apps,
				   so the .subCategory bullet-suppression CSS and the
				   closest('.subCategory') click-handler logic both apply. */
				$cat .= "<li class='subCategory'><ul>";
				/* Auto-generated "All" entry at the top: shares the parent's
				   data-category so it fetches everything under the parent. The
				   parent itself no longer fetches on click — it only toggles the
				   sub menu. caCategoryAll marks it so cookie-restore prefers it
				   over the parent when both match the same data-category. */
				$safeCat = htmlspecialchars((string)$category['Cat'], ENT_QUOTES, 'UTF-8');
				$cat .= "<li class='categoryMenu caMenuItem nonDockerSearch caCategoryAll' data-category='{$safeCat}'>".tr("All")."</li>";
				foreach($category['Sub'] as $subcategory) {
					$cat .= "<li class='categoryMenu caMenuItem nonDockerSearch' data-category='{$subcategory['Cat']}'>".$subcategory['Des']."</li>";
				}
				$cat .= "</ul></li>";
			}
		}
		$templates = &$GLOBALS['templates'];
		foreach ($templates as $template) {
			if ( ($template['Private']??null) == true && ! $template['Blacklist']) {
				$cat .= "<li class='categoryMenu caMenuItem nonDockerSearch' data-category='PRIVATE'>".tr("Private Apps")."</li>";
				break;
			}
		}
	}
	postReturn(["categories"=>$cat]);
}

/**
 * Return the rendered HTML for the per-app description popup.
 *
 * @return void
 */
function getPopupDescription() {
	$appNumber = getPost("appPath","");
	postReturn(getPopupDescriptionSkin($appNumber));
}

/**
 * Return the rendered HTML for the per-repository description popup.
 *
 * @return void
 */
function getRepoDescription() {
	$repository = html_entity_decode(getPost("repository",""),ENT_QUOTES);
	postReturn(getRepoDescriptionSkin($repository));
}

/**
 * Dev-mode Plugin/Template button backend: fetch a URL and return its bytes as
 * JSON for the diff modal overlay (Template = single column raw; Plugin =
 * two-column raw vs. entity-decoded so the dev can see exactly what the .plg
 * looks like after &name; / &version; / &MD5; etc. are substituted).
 *
 * Goes through caFetchCachedSource so the modal shares one on-disk copy with
 * the sidebar's Changes loader (templates-community), and gates on
 * caIsPublicHttpUrl so a stale template URL can't be coerced into an internal
 * SSRF target. When the `decode` POST flag is set, also returns a parsed
 * entity table in the `decoded` field — empty when the document is unparseable.
 */
function getDevRawURL() {
	if (($GLOBALS['caSettings']['dev'] ?? null) !== "yes") {
		postReturn(["ok"=>false, "message"=>tr("Dev mode is not enabled")]);
		return;
	}
	$url = trim((string)getPost("url", ""));
	if ($url === "") {
		postReturn(["ok"=>false, "message"=>tr("Missing URL")]);
		return;
	}
	if (!caIsPublicHttpUrl($url)) {
		postReturn(["ok"=>false, "message"=>tr("URL is not allowed")]);
		return;
	}
	/* Share the templates-community cache with the sidebar Changes loader so
	   opening the modal right after the sidebar populates is a disk hit, and
	   re-opening the modal for the same app skips the network entirely. */
	$cacheName = caCacheKeyForUrl($url);
	$content = $cacheName !== ""
		? caFetchCachedSource($url, $cacheName)
		: download_url($url, "", 30);
	if (!is_string($content) || $content === "" || trim($content) === "") {
		postReturn(["ok"=>false, "message"=>tr("Could not download")." ".$url]);
		return;
	}
	$response = ["ok"=>true, "content"=>$content];
	if (((string)getPost("decode", "")) === "1") {
		/* Hand the parsed entity table to the client (rather than a pre-decoded
		   string) so the JS can highlight each substitution site as it walks
		   the raw text — the decoded column is built character-by-character
		   with the replacements wrapped in <span class='ca_entitySub'>. */
		$response['entities'] = caExtractXmlEntities($content);
	}
	postReturn($response);
}

/**
 * Normalize a template's docker Repository field to canonical owner/name:tag
 * form so cross-repo comparison treats `nginx`, `library/nginx`, `_/nginx`,
 * `library/nginx:latest`, `ghcr.io/linuxserver/nginx`, and
 * `lscr.io/linuxserver/nginx:latest` consistently. Rules:
 *
 *   - Leading registry hostname is dropped — first path segment is treated
 *     as a registry when it contains `.` or `:` (port) or is exactly
 *     `localhost`. So `ghcr.io/owner/c` collapses to `owner/c`, which then
 *     matches the Docker Hub form `owner/c`. Same-registry cross-maintainer
 *     pairs still match each other because both sides shed the same prefix.
 *   - `_/foo` and bare `foo` (no slash) both become `library/foo`.
 *   - Missing tag → `:latest`. Tag detection looks at the colon position
 *     relative to the last slash so a `host:port/` prefix (when the registry
 *     strip above declines to fire) doesn't get its port misread as a tag.
 *   - Lowercased throughout — Docker reference grammar is case-insensitive
 *     for hostnames and namespace/name segments.
 *
 * @param  mixed  $repo Raw `Repository` field.
 * @return string Canonical key, or "" when the input is empty.
 */
function caNormalizeDockerRepo($repo) {
	$repo = strtolower(trim((string)$repo));
	if ($repo === "") return "";

	/* Strip registry hostname (ghcr.io/, lscr.io/, quay.io/,
	   registry.hub.docker.com/, localhost:5000/, …) so the path beyond it can
	   match the Docker Hub form. Detection follows Docker's reference grammar:
	   a leading segment qualifies as a hostname when it carries a dot, a port
	   colon, or is exactly `localhost`. */
	$firstSlash = strpos($repo, "/");
	if ($firstSlash !== false) {
		$first = substr($repo, 0, $firstSlash);
		if ($first === "localhost" || strpos($first, ".") !== false || strpos($first, ":") !== false) {
			$repo = substr($repo, $firstSlash + 1);
		}
	}

	if (strpos($repo, "_/") === 0) {
		$repo = "library/" . substr($repo, 2);
	} elseif (strpos($repo, "/") === false) {
		$repo = "library/" . $repo;
	}

	$slashPos = strrpos($repo, "/");
	$afterSlash = $slashPos === false ? $repo : substr($repo, $slashPos + 1);
	if (strpos($afterSlash, ":") === false) {
		$repo .= ":latest";
	}
	return $repo;
}

/**
 * Find duplicate-Repository templates, optionally scoped to a single maintainer.
 *
 * Groups every non-repo template by canonical docker Repository (see
 * caNormalizeDockerRepo) and emits all members of any group with ≥2 entries.
 *
 *   - `$repository === null` → return every duplicate across the whole feed.
 *   - `$repository === "Foo"` → return every duplicate group that has at
 *     least one member with `RepoName === "Foo"`, and emit *all* members of
 *     those groups (so both the clicked repo's entry and any cross-repo
 *     copies are visible side by side).
 *
 * Entries are deduped on Path|RepoName|Name (the closest thing to a stable
 * identity in $GLOBALS['templates']) and sorted with mySort.
 *
 * @param  array<int,array<string,mixed>> $templates  $GLOBALS['templates'] or equivalent.
 * @param  string|null                    $repository Maintainer filter, or null for all repos.
 * @return array<int,array<string,mixed>>             Templates to display.
 */
function caFindDuplicateTemplates(array $templates, $repository = null) {
	$repoIndex = [];
	foreach ($templates as $template) {
		if (!empty($template['RepositoryTemplate'])) continue;
		/* Language packs have no docker Repository — without this guard they'd
		   all normalize to the same `library/:latest` key and collide as a
		   single giant phantom duplicate group. */
		if (!empty($template['Language'])) continue;
		/* Branch templates are per-tag expansions of a lead (the parser at the
		   top of exec.php emits them with BranchName set and Displayable=false).
		   They share the lead's RepoName but differ only in tag, so they'd
		   otherwise self-cluster against their own lead as fake duplicates.
		   Only the lead — which carries BranchID and no BranchName — counts. */
		if (!empty($template['BranchName'])) continue;
		$key = caNormalizeDockerRepo($template['Repository'] ?? "");
		if ($key === "") continue;
		$repoIndex[$key][] = $template;
	}

	$duplicates = [];
	$seen = [];
	foreach ($repoIndex as $entries) {
		if (count($entries) < 2) continue;

		if ($repository !== null) {
			/* Per-maintainer view: keep the group only when this maintainer
			   actually publishes the image — otherwise the user clicked a
			   repo that has nothing to do with this collision. */
			$touchesRepo = false;
			foreach ($entries as $entry) {
				if (($entry['RepoName'] ?? "") === $repository) { $touchesRepo = true; break; }
			}
			if (!$touchesRepo) continue;
		}

		foreach ($entries as $entry) {
			$dedupeKey = ($entry['Path'] ?? '').'|'.($entry['RepoName'] ?? '').'|'.($entry['Name'] ?? '');
			if (isset($seen[$dedupeKey])) continue;
			$seen[$dedupeKey] = true;
			$duplicates[] = $entry;
		}
	}

	mySort($duplicates);
	return $duplicates;
}

/**
 * Dev + admin only: render the duplicate-Repository templates touching a repo.
 *
 * Thin wrapper around caFindDuplicateTemplates() that scopes to the clicked
 * maintainer and pipes the result through the same display_apps() pipeline
 * that get_content uses, so the JS side hands the response straight to
 * updateDisplay(). The all-repos variant is reached through the "Duplicates"
 * menu item, which routes through get_content (action=duplicates) so it
 * participates in normal category navigation and state restore.
 *
 * @return void
 */
function getRepoDuplicates() {
	if (!caIsAdmin()) {
		postReturn(["error"=>tr("Not authorized")]);
		return;
	}

	$repository = html_entity_decode(getPost("repository", ""), ENT_QUOTES);
	if ($repository === "") {
		postReturn(["error"=>tr("Missing repository")]);
		return;
	}

	$templates = &$GLOBALS['templates'];
	if (empty($templates)) {
		postReturn(["display_data"=>["header"=>"<div class='ca_NoAppsFound'>".tr("No Matching Applications Found")."</div>", "cards"=>[], "scripts"=>"", "totalApps"=>0, "pageNumber"=>1]]);
		return;
	}

	$duplicates = caFindDuplicateTemplates($templates, $repository);
	$displayApplications = ['community' => $duplicates];

	@unlink(CA_PATHS['repositoriesDisplayed']);
	@unlink(CA_PATHS['dockerSearchActive']);
	@unlink(CA_PATHS['startupDisplayed']);
	writeJsonFile(CA_PATHS['community-templates-displayed'], $displayApplications);
	@unlink(CA_PATHS['community-templates-allSearchResults']);
	@unlink(CA_PATHS['community-templates-catSearchResults']);

	postReturn(['display_data' => display_apps(1, false, false, true)]);
}


/**
 * Spawn a per-container live-stats nchan publisher on demand.
 *
 * One publisher process per container being watched. The sidebar passes
 * its container name; if a script is already running with that exact
 * container as its first argument (pgrep --ns $$ -f matches the full
 * command line including args), this call is a no-op. Otherwise the
 * script gets spawned with the container as argv[1] and starts publishing
 * to nchan channel `stats_<containerName>`.
 *
 * Why one-per-container vs. one-shared-for-all: Docker's stats API is
 * per-container with no bulk endpoint, so a single shared publisher
 * walking every running container scales linearly with the host's total
 * container count regardless of how many viewers there are. A per-
 * container publisher does ONE Docker call per tick and only runs when
 * someone's actually watching that container — the cost scales with
 * viewers (the right axis), not with what's installed.
 *
 * The pidfile and self-termination conventions are the same as the
 * shared model: publish() with abort=true strips the script back out
 * of /var/run/nchan.pid and exit()s ~10s after the last subscriber drops.
 *
 * @return void
 */
function startLiveStatsPublisher() {
	/* Server-side feature gate. Mirrors the same two checks
	   getPopupDescriptionSkin() uses to decide whether to render the
	   live-stats block in the sidebar HTML:
	     - User has flipped the "Display usage graphs" setting on.
	     - Unraid OS is responsive (>7.1.9999 by version_compare).
	   Without this gate, a hand-crafted POST could spawn a publisher
	   process even when the feature is disabled in Settings (or on an
	   OS that doesn't render the sidebar block at all). Fail fast
	   before any pgrep/exec runs. */
	$usageGraphsEnabled  = ($GLOBALS['caSettings']['displayUsageGraphs'] ?? "no") === "yes";
	$liveStatsResponsive = version_compare((string)($GLOBALS['caSettings']['unRaidVersion'] ?? "0"), "7.1.9999", ">");
	if (!$usageGraphsEnabled || !$liveStatsResponsive) {
		postReturn(['ok' => false, 'error' => 'live stats disabled']);
		return;
	}

	$containerName = trim((string)getPost("container", ""));
	if ($containerName === "" || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,254}$/', $containerName)) {
		postReturn(['ok' => false, 'error' => 'invalid container name']);
		return;
	}

	$docroot   = $_SERVER['DOCUMENT_ROOT'] ?? '/usr/local/emhttp';
	$scriptAbs = "$docroot/plugins/community.applications/scripts/caLiveStats.php";

	if (!is_file($scriptAbs)) {
		postReturn(['ok' => false, 'error' => 'publisher not installed']);
		return;
	}

	/* Dedupe per container: pgrep -f matches the full command line, so the
	   pattern "<absPath> <name>" hits only the publisher for THIS container.
	   Two sidebars on different containers spawn two scripts; two sidebars
	   on the same container share one. */
	$pids = [];
	$pgrepPattern = $scriptAbs . ' ' . $containerName;
	@exec('pgrep --ns $$ -f ' . escapeshellarg($pgrepPattern), $pids, $rv);
	if ($rv === 0 && !empty($pids)) {
		postReturn(['ok' => true, 'status' => 'already_running', 'pid' => (int)$pids[0]]);
		return;
	}

	/* Deliberately NOT touching /var/run/nchan.pid. That registry is for
	   .page files that declare Nchan=… so DefaultPageLayout.php can keep
	   their publisher always-on (auto-respawn at every page render). Our
	   publishers are on-demand instead: spawned by this endpoint only,
	   terminated by publish()'s abort path once nobody's watching. Adding
	   ourselves there would invite the auto-respawn loop to re-launch us
	   without our argv, and removeNChanScript() — keyed by script path,
	   not by argv — would tangle multiple per-container publishers
	   together at cleanup. The pidfile mechanism just doesn't model our
	   "spawn-per-viewer" lifecycle. */
	@exec(escapeshellarg($scriptAbs) . ' ' . escapeshellarg($containerName) . ' >/dev/null 2>&1 &');

	postReturn(['ok' => true, 'status' => 'started']);
}


/**
 * Sidebar README/Changes loader backend.
 *
 * The browser used to fetch README.md / .plg / template XML directly from
 * raw.githubusercontent.com etc. via fetch(). Repo hosts that don't set
 * Access-Control-Allow-Origin (anything other than raw.github.* basically)
 * broke under CORS. Routing the fetch through PHP avoids that — and reusing
 * caFetchCachedSource means concurrent sidebar opens dedupe through its
 * per-URL flock and repeat opens skip the network on a disk hit.
 *
 * Inputs (POST):
 *   url       Absolute https URL to fetch
 *   repoName  RepoName from the template entry (drives the cache file name)
 *   appName   Template Name (folded into the readme cache file name so two
 *             templates from the same repo don't share one README cache file)
 *   kind      "readme" or "changes"
 *
 * Cache file naming (under CA_PATHS['templates-community']):
 *   readme  → {alphaNumeric(repoName . appName)}-{sha256(url)}-README.md
 *   changes → {alphaNumeric(repoName)}-{sanitisedBasename(url)}   (preserves .plg / .xml)
 *
 * A README.md on a repository's HEAD goes through caFetchGithubReadme instead,
 * which also remembers that a repository has none.
 *
 * The changes of an installed plugin come from Unraid's own copy of the .plg, see
 * caInstalledPluginSource(). It has a version only when it is an update.
 *
 * Response: { ok: true, content: "<file contents>", version: "<version of a plugin>" }
 *           { ok: false, message: "<reason>" }
 *
 * @return void
 */
function caFetchSidebarSource() {
	$url      = trim((string)getPost("url", ""));
	$repoName = trim((string)getPost("repoName", ""));
	$appName  = trim((string)getPost("appName", ""));
	$kind     = (string)getPost("kind", "");

	if ($url === "" || !caIsPublicHttpUrl($url)) {
		postReturn(["ok"=>false, "message"=>tr("URL is not allowed")]);
		return;
	}
	if (!in_array($kind, ["readme", "changes"], true)) {
		postReturn(["ok"=>false, "message"=>tr("Unknown source kind")]);
		return;
	}

	/* No ReadMe in the template: the sidebar asks for the repository's own. */
	if ($kind === "readme" && preg_match('#^https://raw\.githubusercontent\.com/[A-Za-z0-9-]+/[A-Za-z0-9._-]+/HEAD/README\.md$#D', $url)) {
		$content = caFetchGithubReadme($url);
		if ($content === "") {
			postReturn(["ok"=>false, "message"=>tr("Could not download")." ".htmlspecialchars($url, ENT_QUOTES)]);
			return;
		}
		postReturn(["ok"=>true, "content"=>$content]);
		return;
	}

	$plugin = false;
	if ($kind === "changes") {
		// The sidebar adds the time of the feed to the URL.
		$feedTime = preg_match('/\?v=\d+$/D', $url, $match) ? $match[0] : "";
		$plugin = searchArray($GLOBALS['templates'], 'PluginURL', substr($url, 0, strlen($url) - strlen($feedTime)));
	}
	if ($plugin !== false && checkInstalledPlugin($GLOBALS['templates'][$plugin])) {
		$file = caInstalledPluginSource($GLOBALS['templates'][$plugin], $feedTime);
		$content = $file === "" ? "" : (string)@file_get_contents($file);
		if ($content === "") {
			postReturn(["ok"=>false, "message"=>tr("Could not download")." ".htmlspecialchars($url, ENT_QUOTES)]);
			return;
		}
		$xml = strpos($file, "/tmp/plugins/") === 0 ? @simplexml_load_string($content) : false;
		postReturn(["ok"=>true, "content"=>$content, "version"=>$xml ? (string)$xml['version'] : ""]);
		return;
	}

	$safeRepo = alphaNumeric($repoName);
	if ($safeRepo === "") {
		/* No usable RepoName — fall back to a URL hash so we still cache rather
		   than re-fetching every open. Keeps behaviour graceful if a future
		   feed entry forgets RepoName. */
		$safeRepo = substr(hash("sha256", $url), 0, 16);
	}

	if ($kind === "readme") {
		/* Keep the readable repo/app slug, but bind the cache entry to the
		   exact source URL. Distinct names can collapse to the same slug. */
		$cacheName = alphaNumeric($safeRepo . $appName) . "-" . hash("sha256", $url) . "-README.md";
	} else {
		$path = (string)parse_url($url, PHP_URL_PATH);
		$base = basename($path);
		/* Allow letters, digits, dot, dash, underscore; everything else (incl.
		   slashes, query bits that slipped through parse_url, traversal dots)
		   collapses to underscore. caFetchCachedSource also rejects "/", "\\"
		   and ".." — this is the first line of defense. */
		$base = preg_replace('/[^A-Za-z0-9._-]+/', '_', $base);
		if ($base === "" || $base === "." || $base === "..") {
			$base = "source";
		}
		/* Short URL hash between repo name and basename so distinct source
		   URLs that happen to share a basename (e.g. two branches of the
		   same .plg in the same repo, or any two templates named the same
		   way under different paths) don't collide on disk and return
		   each other's bodies. 8 hex chars = 32 bits; vanishingly small
		   collision risk for the handful of templates per repo. */
		$urlHash = substr(hash("sha256", $url), 0, 8);
		$cacheName = $safeRepo . "-" . $urlHash . "-" . $base;
	}

	// No spaces in the on-disk filename — annoying to handle at the console.
	$cacheName = str_replace(' ', '', $cacheName);

	$content = caFetchCachedSource($url, $cacheName);
	if ($content === "") {
		postReturn(["ok"=>false, "message"=>tr("Could not download")." ".htmlspecialchars($url, ENT_QUOTES)]);
		return;
	}
	$response = ["ok"=>true, "content"=>$content];
	if ($plugin !== false) {
		$xml = @simplexml_load_string($content);
		$response['version'] = $xml ? (string)$xml['version'] : "";
	}
	postReturn($response);
}

/**
 * Sidebar change log of a container: the release notes of its image.
 *
 * Inputs (POST): repository and project, both as in the template.
 *
 * Response: { ok: true, source: "owner/repo", releases: [{title, url, date, html}] }
 *           { ok: false }
 *
 * @return void
 */
function caFetchContainerReleases() {
	$repository = trim((string)getPost("repository", ""));
	$project    = trim((string)getPost("project", ""));
	$found = $repository === "" ? null : caContainerReleases($repository, $project);
	if (!$found) {
		postReturn(["ok"=>false]);
		return;
	}
	$releases = array_map(static function ($release) {
		$release['date'] = $release['time'] ? tr(date("M j, Y", $release['time']), 0) : "";
		return $release;
	}, $found['releases']);
	postReturn(["ok"=>true, "source"=>$found['source'], "releases"=>$releases]);
}

/**
 * Commits button in a plugin's change log. Dev mode only.
 *
 * Inputs (POST): url, the plugin's PluginURL.
 *
 * Response: { ok: true, source: "owner/repo", url, commits: [{title, body, author, url, date}] }
 *           { ok: false }
 *
 * @return void
 */
function caFetchPluginCommits() {
	$found = ($GLOBALS['caSettings']['dev'] ?? null) === "yes" ? caPluginCommits((string)getPost("url", "")) : null;
	if (!$found) {
		postReturn(["ok"=>false]);
		return;
	}
	$commits = array_map(static function ($commit) {
		$commit['date'] = $commit['time'] ? tr(date("M j, Y", $commit['time']), 0) : "";
		return $commit;
	}, $found['commits']);
	postReturn(["ok"=>true, "source"=>$found['source'], "url"=>$found['url'], "commits"=>$commits]);
}

/**
 * Pull `<!ENTITY name "value">` declarations out of a .plg's DOCTYPE block and
 * return them as a name=>value array. Plugin XML uses simple internal entities
 * (name, version, MD5, the download URL, etc.) referenced as &name; throughout
 * the body — that's everything we need for the decoded-side highlight view.
 *
 * Regex-based on purpose: DOMDocument with LIBXML_NOENT would normalize the
 * output (whitespace, attribute quoting) and we'd lose the line-for-line
 * alignment with the raw column. Cross-references between entities (e.g.,
 * `<!ENTITY full "&name;-&version;">`) are resolved with up to 5 passes so the
 * value handed to the JS is already fully expanded.
 *
 * @return array<string,string>
 */
function caExtractXmlEntities(string $xml): array {
	$entities = [];
	if (!preg_match('/<!DOCTYPE[^\[]*\[(.*?)\]\s*>/s', $xml, $dtMatch)) {
		return $entities;
	}
	$dtd = $dtMatch[1];
	if (!preg_match_all('/<!ENTITY\s+([A-Za-z_][\w.-]*)\s+(?:"([^"]*)"|\'([^\']*)\')\s*>/s', $dtd, $matches, PREG_SET_ORDER)) {
		return $entities;
	}
	$predef = ['&amp;'=>'&', '&lt;'=>'<', '&gt;'=>'>', '&quot;'=>'"', '&apos;'=>"'"];
	foreach ($matches as $m) {
		$name = $m[1];
		$value = ($m[2] !== '' ? $m[2] : ($m[3] ?? ''));
		$entities[$name] = strtr($value, $predef);
	}
	/* Resolve entity-in-entity references with a small fixed-point loop. Five
	   passes covers any realistic .plg; the loop bails early when nothing
	   changed. Self-references and unresolved names are left as-is. */
	for ($pass = 0; $pass < 5; $pass++) {
		$changed = false;
		foreach ($entities as $name => $value) {
			$expanded = preg_replace_callback('/&([A-Za-z_][\w.-]*);/', function($m) use ($entities, $name) {
				if ($m[1] === $name) return $m[0];
				return $entities[$m[1]] ?? $m[0];
			}, $value);
			if ($expanded !== $value) {
				$entities[$name] = $expanded;
				$changed = true;
			}
		}
		if (!$changed) break;
	}
	return $entities;
}

/** Compare the attempted batch with fresh Docker and installed-plugin state. */
function verifyMultiInstall() {
	global $DockerClient;
	$raw = $_POST['apps'] ?? null;
	$apps = is_string($raw) ? json_decode($raw, true) : null;
	if (!is_array($apps) || !is_array($apps['docker'] ?? null) || !is_array($apps['plugin'] ?? null)) {
		postReturn(['error' => 'Invalid application list']);
		return;
	}
	foreach (array_merge($apps['docker'], $apps['plugin']) as $name) {
		if (!is_string($name) || $name === '') {
			postReturn(['error' => 'Invalid application name']);
			return;
		}
	}
	// The Docker task does not go through CA, so its cached container list is stale now.
	if ($apps['docker']) caDropInfoCache();
	// Do not use CA's cached container list or saved templates as install evidence.
	$containers = $apps['docker'] ? $DockerClient->getDockerContainers() : [];
	$installedDocker = array_column($containers, 'Name');
	$installedPlugins = array_map('basename', glob('/var/log/plugins/*.plg') ?: []);
	$missing = [];
	foreach (array_unique($apps['docker']) as $name) {
		if (!in_array($name, $installedDocker, true)) $missing[] = $name;
	}
	foreach (array_unique($apps['plugin']) as $url) {
		$path = parse_url($url, PHP_URL_PATH);
		$name = is_string($path) ? basename($path) : '';
		if ($name === '' || !in_array($name, $installedPlugins, true)
			|| !caPluginUrlMatchesTemplate((string) ca_plugin('pluginURL', '/var/log/plugins/'.$name), $url)) {
			$missing[] = $name !== '' ? $name : $url;
		}
	}
	postReturn(['missing' => $missing]);
}

/**
 * Check a batch of stored docker templates (Previous Apps multi-install) for
 * host-port conflicts and missing Docker networks. The multi-install pushes templates straight to dockerMan
 * with no per-app input, so any that collide must be installed individually via
 * the sidebar instead. Returns the conflicting ones so the client can skip them.
 *
 * Conflicts are tested in list order against a running set of taken ports that
 * starts with what is already in use (live plus stopped bridge containers) and
 * grows as each non-conflicting app is accepted. So an app is flagged if it
 * collides with the host OR with an earlier-accepted app in the same batch; the
 * earlier app stays, the later one is dropped. The first app never self-conflicts.
 *
 * Reads POST templates (JSON array of app names, as sent by installMulti - the
 * checkbox data-name). Each resolves to its saved dockerMan template
 * (my-NAME.xml). No port conflicts are returned when the "Adjust Ports" setting is off.
 * Also returns each missing network, whether CA can create it, and the apps that need
 * it, because Unraid would silently install those apps with no network. A network
 * shared with another container of the batch is not missing: those containers come
 * first in the returned order, which the client installs in. If that container waits
 * for a network CA can create, the apps sharing it are listed under that network too.
 * Also returns the names that already belong to a container, read from Docker
 * itself, because installing one of those would replace that container.
 * Every batch asks here first, plugin-only ones too, so this is also where a batch
 * is refused (feedPending) until the full feed has downloaded.
 * Calls postReturn().
 *
 * @return void
 */
function checkMultiPortConflicts() {
	global $DockerClient;
	if ( ! is_file(CA_PATHS['community-templates-info-full']) ) {
		postReturn(["feedPending"=>true]);
		return;
	}
	$names = json_decode(getPost("templates", "[]"), true);
	if ( ! is_array($names) ) $names = [];
	if ( ! $names ) {
		postReturn(["conflicts"=>[], "existing"=>[], "networks"=>[], "order"=>[]]);
		return;
	}
	// Ignore case: Docker does not, but both containers would use the same template file on the flash drive.
	$wantedNames = array_map(function($name) { return strtolower((string)$name); }, $names);
	$existing = array_values(array_filter(array_column($DockerClient->getDockerContainers(), 'Name'), function($name) use ($wantedNames) { return in_array(strtolower($name), $wantedNames, true); }));

	$conflicting = [];
	$networks = [];
	$accepted = [];
	$waiting = [];
	$portSkipped = [];
	$templates = [];
	foreach ($names as $name) {
		// update_container resolves these names to my-NAME.xml in templates-user;
		// match that, with a space->dash fallback for older saved filenames.
		$path = CA_PATHS['dockerManTemplates']."/my-".$name.".xml";
		if ( ! is_file($path) )
			$path = CA_PATHS['dockerManTemplates']."/my-".str_replace(" ","-",$name).".xml";
		$templates[$name] = readXmlFile($path, false, false) ?: [];
	}
	$order = caNetworkContainersFirst($templates);
	$checkPorts = ($GLOBALS['caSettings']['adjustPorts'] ?? "yes") === "yes";
	$taken = $checkPorts ? caBuildTakenPorts(array_merge(getPortsInUse(), getStoppedBridgePorts(getAllInfo()))) : [];
	foreach ($order as $name) {
		$template = $templates[$name];
		if ( ! $template ) continue;
		$container = caTemplateNetworkContainer($template);
		// The container it shares a network with was just dropped, so this app goes with it.
		if ( isset($portSkipped[$container]) ) {
			$portSkipped[$name] = true;
			$conflicting[] = ["name"=>$name, "container"=>$container];
			continue;
		}
		// Before the networks, so none is created for an app that cannot be installed anyway.
		$ports = $checkPorts ? getTemplateBridgePorts($template) : [];
		if ( array_intersect_key(array_flip($ports), $taken) ) {
			$portSkipped[$name] = true;
			$conflicting[] = ["name"=>$name];
			continue;
		}
		$missing = caMissingTemplateNetworks($template, array_merge($accepted, array_map('strval', array_keys($waiting))));
		$missing += $waiting[$container] ?? [];
		foreach ($missing as $network => $create) {
			$key = $network.($create ? " create" : "");
			$networks[$key] = $networks[$key] ?? ["network"=>(string)$network, "create"=>$create, "apps"=>[]];
			$networks[$key]["apps"][] = $name;
		}
		// Ports on a missing network are checked when the client asks again with it in place.
		if ( $missing ) {
			if ( ! in_array(false, $missing, true) ) $waiting[$name] = $missing;
			continue;
		}
		// Accepted - reserve its ports so later apps in the batch see them.
		foreach ($ports as $port) $taken[$port] = true;
		$accepted[] = $name;
	}
	postReturn(["conflicts"=>$conflicting, "existing"=>$existing, "networks"=>array_values($networks), "order"=>$order]);
}

/**
 * Build the dockerMan install XML for a container template and write it to disk.
 *
 * Reads POST xml (template path) and type ("second" for rename flow), looks
 * the template up in $GLOBALS['templates'], normalizes networking/paths/ports/
 * tailscale-state-dir, optionally auto-adjusts conflicting host ports, and
 * writes the rendered XML to the chosen install path. Calls postReturn().
 *
 * @return void
 */
function createXML() {

	/* Slim-feed path leaves the full cache absent — only the slim-feed
	   download wrote the small cache; the full-cache write is deferred
	   to hydrateFullFeedWork (kicked off by JS) or the fallback full-feed
	   branch of force_update. If a fast-clicker hits Install before the
	   background hydrate completes, run hydration synchronously here so
	   adjustTemplatePorts() and the rest of the install pipeline have
	   Config + Network. The tempFiles directory is wiped on every feed
	   refresh, so file existence is a sufficient freshness signal. */
	if ( ! is_file(CA_PATHS['community-templates-info-full']) ) {
		$hydrationStatus = hydrateFullFeedWork();
		if ($hydrationStatus === 'refresh_required') {
			postReturn(['feedMismatch' => true]);
			return;
		}
		if ($hydrationStatus === 'failed') {
			postReturn(['error' => tr('Application details are unavailable. Refresh the application feed and try again.')]);
			return;
		}
	}

	getFullGlobals();

	$dockerSettings = parse_ini_file(CA_PATHS['dockerSettings']);
	$xmlFile = getPost("xml","");
	$type = getPost("type","");
	if ( ! $xmlFile ) {
		postReturn(["error"=>"CreateXML: XML file was missing"]);
		return;
	}
	$templates = &$GLOBALS['templates'];
	if ( ! $templates ) {
		postReturn(["error"=>"Create XML: templates file missing or empty"]);
		return;
	}
	if ( !startsWith($xmlFile,"/boot/") ) {
		$index = searchArray($templates,"Path",$xmlFile);
		if ( $index === false ) {
			postReturn(["error"=>"Create XML: couldn't find template with path of $xmlFile"]);
			return;
		}
		$template = $templates[$index];
		if (!caIsTemplateWritePath($xmlFile)) {
			postReturn(["error" => tr("Invalid template destination")]);
			return;
		}

		// The popup sends counted when it builds a template again, so one install counts once.
		// Runs in the background because nothing here uses the result, and the install would wait for it.
		// -f skips the error page, which many apps get because they have no file there.
		// -g sends brackets in the name as they are. Without it curl makes a request for each match.
		if ( ! getPost("counted","") ) {
			$countURL = CA_PATHS['RepositoryAssets'].str_replace("/","___",explode(":",$template['Repository'])[0]);
			exec("curl -gfsL --proto =https --max-redirs 5 -m 60 -A '' -o /dev/null ".escapeshellarg($countURL)." >/dev/null 2>&1 &");
		}

		if ( $template['OriginalOverview'] ?? false )
			$template['Overview'] = $template['OriginalOverview'];
		if ( $template['OriginalDescription'] ?? false )
			$template['Description'] = $template['OriginalDescription'];

		$template['Icon'] = $template['Icon'] ?? "";

// Switch to the server's main Docker network, normally br0, if the Docker form cannot use the template's network.
		if ( isset($template['Networking']['Mode']) || isset($template['Network']) ) {
			// The form only accepts the container: prefix in lower case.
			$template['Network'] = preg_replace('/^container:/i','container:',caTemplateNetwork($template));
			$networkNote = caMissingNetworkNote($template['Network']);
			if ( $networkNote ) {
				$missingNetwork = $template['Network'];
				$template['Network'] = array_values(array_intersect(['br0','bond0','eth0','wlan0'],DockerUtil::custom()))[0] ?? 'none';
				unset($template['Networking']['Mode']);
				// Shown by the AddContainer popup, the same way as the port changes below.
				$networkNote .= " ".sprintf(tr('Network changed to <strong>%s</strong>.'),$template['Network']);
				$portAdjustMessage = ["title" => tr("Network changed"), "text" => $networkNote];
			}
		}
		// Docker ignores the network above when the extra parameters set one.
		if ( caExtraParameter($template,'net(?:work)?') !== "" ) {
			unset($missingNetwork,$portAdjustMessage);
			$networkNote = $extraNetworkNote = caExtraNetworkNote($template);
			if ( $networkNote )
				$portAdjustMessage = ["title" => tr("Network not available"), "text" => $networkNote];
		}
// Handle paths directly referencing disks / poola that aren't present in the user's system, and replace the path with the first disk present
		// Only what is mounted is really there. disks.ini also has empty slots, the other devices of a pool, and the boot pool
		preg_match_all('#^\S+ (/mnt/\S+)#m',(string)@file_get_contents(CA_PATHS['mounts']),$mounts);
		$mounts = array_map('stripcslashes',$mounts[1]); // a space is \040
		$pools = $disks = [];
		foreach (@parse_ini_file(CA_PATHS['disksINI'],true) ?: [] as $disk) {
			if ( ! in_array("/mnt/".($disk['name'] ?? ""),$mounts,true) ) continue;
			if ( ($disk['type'] ?? "") === "Cache" ) $pools[] = $disk['name'];
			if ( ($disk['type'] ?? "") === "Data" ) $disks[] = $disk['name'];
		}

		// Prefer the pool named cache, then the other pools, then the disks
		$newDisk = in_array("cache",$pools,true) ? "cache" : ($pools[0] ?? $disks[0] ?? "");

		// Paths on anything that is mounted have to stay, such as user0 and the folders of Unassigned Devices
		array_push($mounts,"/mnt/disks","/mnt/remotes","/mnt/addons","/mnt/rootshare");

		// check to see if user shares enabled
		$unRaidVars = parse_ini_file(CA_PATHS['unRaidVars']);
		if ( $unRaidVars['shareUser'] == "e" )
			$mounts[] = "/mnt/user";
		$appdataPath = rtrim($dockerSettings['DOCKER_APP_CONFIG_PATH'] ?? "","/");
		if ( @is_array($template['Data']['Volume']) ) {
			$testarray = $template['Data']['Volume'];
			if ( ( ! isset($testarray[0]) ) || ( ! is_array($testarray[0]) ) ) $testarray = [$testarray];
			foreach ($testarray as &$volume) {
				if ( ! ($volume['HostDir'] ?? false) )
					continue;

				$volume['HostDir'] = fixPathCase(fixHostPath($volume['HostDir'],$appdataPath,$mounts,$newDisk));
			}
			$template['Data']['Volume'] = $testarray;
		}

		$foundTSDir = false;
		if ( $template['Config'] ?? false ) {
			$testarray = $template['Config'] ?: [];
			if (!($testarray[0]??false)) $testarray = [$testarray];

			foreach ($testarray as &$config) {
				if ( is_array($config['@attributes']) ) {
					if ( $config['@attributes']['Type'] == "Path" ) {
						// handles where a container path is effectively a config path but it doesn't begin with /config
						if ( startsWith($config['value'],CA_PATHS['defaultAppdataPath']) || startsWith($config['@attributes']['Default'],CA_PATHS['defaultAppdataPath']) ) {
							if ( ! in_array($config['@attributes']['Target'],["/config","/data"]) ) {
								if ( ! ($TSFallBackDir ?? false) ) {
									$TSFallBackDir  = $config['@attributes']['Target'] ?? "";
								}
							} else {
								$foundTSDir = true;
								$TSFallBackDir = "";
							}
						}
						$config['value'] = fixHostPath($config['value'] ?? "",$appdataPath,$mounts,$newDisk);
						$config['@attributes']['Default'] = fixHostPath($config['@attributes']['Default'] ?? "",$appdataPath,$mounts,$newDisk);

						// Use pre-existing folders only differing by "case". Don't change the default if a value exists
						if ( $config['value'] )
							$config['value'] = fixPathCase($config['value']);
						else
							$config['@attributes']['Default'] = fixPathCase($config['@attributes']['Default']);
					}
				}
			}
			unset($config);
			$template['Config'] = $testarray;
		}
		$template['Name'] = str_replace(" ","-",$template['Name']);
		// dockerMan removes a container that already has this name, so pick a free one. Ignore case, because
		// the flash drive does: my-Plex.xml and my-plex.xml are the same file there. Ask Docker again,
		// because the stored list misses a container that was added outside of CA.
		$alreadyInstalled = getAllInfo(true);
		$containerNames = array_map('strtolower', array_column($alreadyInstalled, 'Name'));
		$rename = $type == "second" || in_array(strtolower($template['Name']), $containerNames, true);
		while ( $rename && (in_array(strtolower($template['Name']), $containerNames, true) || is_file(CA_PATHS['dockerManTemplates']."/my-{$template['Name']}.xml")) ) {
			$template['Name'] .= "-1";
		}

		if ( empty($template['Config']) ) // handles extra garbage entry being created on templates that are v1 only
			unset($template['Config']);

		// Add in TSStateDir

		if ( version_compare($GLOBALS['caSettings']['unRaidVersion'],"7.0.0",">") && isTailScaleInstalled() ) {
			if ( isset($template['Config']) && (! $foundTSDir) && ($TSFallBackDir ?? false) ) {
				$template['Config'][] = ["@attributes"=>["Display"=>"advanced","Description"=>"Fallback container directory for tailscale state information - Added By Community Applications","Default"=>$TSFallBackDir,"Name"=>"TailScale Fallback State Directory","Target"=>"CA_TS_FALLBACK_DIR","Type"=>"Variable"],"value"=>$TSFallBackDir];
			}
		}

		// Auto-adjust conflicting host ports here, server-side, against the freshly
		// built template (full Config is available post-hydrate). Gated on the
		// "Adjust Ports" setting (default yes); the AddContainer swal tells the user
		// after the fact. Each remap becomes a translated line the client stashes in
		// sessionStorage and shows once on AddContainer load (ca_browser_back_helper.page).
		// Ports in use = live listeners (lsof) PLUS host ports claimed by installed-
		// but-stopped bridge containers (which lsof can't see but would clash on start).
		if ( ($GLOBALS['caSettings']['adjustPorts'] ?? "yes") === "yes" ) {
			$portsInUse = array_merge(getPortsInUse(), getStoppedBridgePorts($alreadyInstalled));
			$portChanges = adjustTemplatePorts($template, $portsInUse);
			$lines = [];
			foreach ($portChanges as $c) {
				$label = htmlspecialchars($c['label'] ?? "", ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
				if ( $label !== "" )
					$lines[] = sprintf(tr('<strong>%1$s</strong> port <strong>%2$s</strong> to <strong>%3$s</strong>'), $label, $c['from'], $c['to']);
				else
					$lines[] = sprintf(tr('port <strong>%1$s</strong> to <strong>%2$s</strong>'), $c['from'], $c['to']);
			}
			// Translate everything here, where CA's language tables are loaded. The
			// AddContainer page that ultimately shows this has no access to CA's tr()
			// tables, so we hand it a ready-to-display {title,text} blob it renders
			// verbatim.
			if ( $lines )
				$portAdjustMessage = [
					"title" => ! empty($networkNote) && empty($extraNetworkNote) ? tr("Network and ports changed") : tr("Conflicting ports adjusted"),
					"text"  => (! empty($networkNote) ? $networkNote."<br><br>" : "").implode("<br>", $lines),
				];
		}

		$xml = makeXML($template);
		if ( $xml === false ) {
			postReturn(["error" => tr("Could not build the template XML (invalid characters in the template)")]);
			return;
		}
		@mkdir(dirname($xmlFile),0777,true);
		if (!caIsTemplateWritePath($xmlFile) || ca_file_put_contents($xmlFile,$xml) === false) {
			postReturn(["error" => tr("Could not save the template XML")]);
			return;
		}
	} elseif ( $type === "user" ) {
		// Reinstall: a previously-installed (now removed) template pushed straight
		// back to dockerMan. Its container is gone, although another one can have the
		// name by now. We must NOT rewrite the user's saved template, so we only
		// CHECK its network, host ports and name and warn via the AddContainer swal. Edit
		// (type "edit") is for a still-installed container and is exempt. The port
		// check is gated on the same "Adjust Ports" setting.
		$storedTemplate = readXmlFile($xmlFile, false, false);
		if ( is_array($storedTemplate) ) {
			$alreadyInstalled = getAllInfo(true);
			$storedNetwork = caTemplateNetwork($storedTemplate);
			$networkNote = caMissingNetworkNote($storedNetwork);
			if ( $networkNote ) {
				$missingNetwork = $storedNetwork;
				if ( startsWith($storedNetwork,"container:") )
					$networkNote .= " ".tr("Otherwise, choose another network before you click Apply.");
				elseif ( caCanCreateNetwork($storedNetwork) )
					$networkNote .= " ".tr("Create it, or choose another network before you click Apply.");
				else
					$networkNote .= " ".tr("Choose another network before you click Apply.");
				$portAdjustMessage = ["title" => tr("Network not available"), "text" => $networkNote];
			}
			if ( caExtraParameter($storedTemplate,'net(?:work)?') !== "" ) {
				unset($missingNetwork,$portAdjustMessage);
				$networkNote = $extraNetworkNote = caExtraNetworkNote($storedTemplate);
				if ( $networkNote )
					$portAdjustMessage = ["title" => tr("Network not available"), "text" => $networkNote];
			}
			if ( ($GLOBALS['caSettings']['adjustPorts'] ?? "yes") === "yes" ) {
				$portsInUse = array_merge(getPortsInUse(), getStoppedBridgePorts($alreadyInstalled));
				$lines = [];
				foreach ( findTemplatePortConflicts($storedTemplate, $portsInUse) as $c ) {
					if ( $c['label'] !== "" )
						$lines[] = sprintf(tr('<strong>%1$s</strong> port <strong>%2$s</strong>'), htmlspecialchars($c['label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $c['port']);
					else
						$lines[] = sprintf(tr('port <strong>%1$s</strong>'), $c['port']);
				}
				if ( $lines )
					$portAdjustMessage = [
						"title" => $networkNote ? tr("Network and port conflicts found") : tr("Port conflicts found"),
						"text"  => ($networkNote ? $networkNote."<br><br>" : "").implode("<br>", $lines)."<br><br>".tr("These ports were not automatically adjusted."),
					];
			}
			// A container added outside of CA can have the name now, with another image. dockerMan removes it on Apply.
			// When only the case differs it stays, but both use the same template file on the flash drive.
			// The form drops spaces from the saved name.
			$storedName = preg_replace('/\s+/', '', (string)($storedTemplate['Name'] ?? ""));
			$sameNames = preg_grep('/^'.preg_quote($storedName, '/').'$/Di', array_column($alreadyInstalled, 'Name'));
			if ( $storedName !== "" && $sameNames ) {
				$replaced = in_array($storedName, $sameNames, true);
				$nameNote = sprintf(
					$replaced ? tr('A container named <strong>%s</strong> already exists, and Apply replaces it. To keep it, enter a name that no other container has before you click Apply.')
						: tr('A container named <strong>%s</strong> already exists. Unraid uses one template file for both names, so the settings of one container could be lost. Enter a name that no other container has before you click Apply.'),
					htmlspecialchars($replaced ? $storedName : reset($sameNames), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
				);
				$portAdjustMessage = ["type" => "warning", "title" => tr("Name already in use"), "text" => $nameNote.(isset($portAdjustMessage) ? "<br><br>".$portAdjustMessage["text"] : "")];
			}
		}
	}
	// Let the popup offer to create the missing network. It then runs createXML again with
	// the same xml and type, so the template keeps the network and its ports are checked.
	if ( isset($missingNetwork) && caCanCreateNetwork($missingNetwork) ) {
		$portAdjustMessage['text'] .= "<br><br>".sprintf(tr('Create network <strong>%s</strong> and use it for this app?'),$missingNetwork);
		$portAdjustMessage['createNetwork'] = [
			"network"      => $missingNetwork,
			"xml"          => $xmlFile,
			"type"         => $type,
			// The popup escapes button labels itself, and tr() already did.
			"confirm"      => html_entity_decode(tr("Create network"), ENT_QUOTES, 'UTF-8'),
			"cancel"       => html_entity_decode(tr("No"), ENT_QUOTES, 'UTF-8'),
			"failedTitle"  => tr("Network not created"),
			"failedText"   => tr("The network could not be created."),
			"updateTitle"  => tr("Network created"),
			"updateText"   => tr("The network was created, but this form could not be updated. Go back to Apps and install the app again."),
		];
	}
	/* Installing a container ends any Docker Hub search it was launched from.
	   Clearing this per-tab flag makes the Apps page reload restore the template
	   results instead of re-running the docker search (see the dockerSearchActive
	   check in the Apps.page bootstrap). */
	@unlink(CA_PATHS['dockerSearchActive']);
	caDropInfoCache();
	postReturn(["status"=>"ok","cache"=>$cacheVolume ?? "","portAdjustMessage"=>isset($portAdjustMessage) ? json_encode($portAdjustMessage) : ""]);
}

/**
 * Create a missing custom Docker network, after the user agreed in the AddContainer popup.
 *
 * Reads POST network. A network that exists by now counts as created. Calls postReturn().
 *
 * @return void
 */
function createDockerNetwork() {
	$network = getPost("network","");
	if ( in_array($network,DockerUtil::custom(),true) ) {
		postReturn(["status"=>"ok"]);
		return;
	}
	if ( ! caCanCreateNetwork($network) ) {
		postReturn(["error"=>tr("The network could not be created.")]);
		return;
	}
	exec("docker network create ".escapeshellarg($network)." 2>&1",$output,$exitCode);
	if ( $exitCode !== 0 ) {
		postReturn(["error"=>htmlspecialchars(implode(" ",$output), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?: tr("The network could not be created.")]);
		return;
	}
	postReturn(["status"=>"ok"]);
}

/**
 * Apply a language-pack selection to dynamix.cfg (display.locale).
 *
 * Reads POST['language']; "en_US" is normalized to "" (default). Errors when
 * the language pack isn't installed.
 *
 * @return void
 */
function switchLanguage() {

	$language = (string)getPost("language","");
	if ( $language == "en_US" )
		$language = "";

	if ( ! caLanguageSelectionAllowed($language, "/usr/local/emhttp/languages") )  {
		postReturn(["error"=>"language $language is not installed"]);
		return;
	}
	$dynamixSettings = @parse_ini_file(CA_PATHS['dynamixSettings'],true);
	$dynamixSettings['display']['locale'] = $language;
	write_ini_file(CA_PATHS['dynamixSettings'],$dynamixSettings);
	caDropInfoCache();
	postReturn(["status"=> "ok"]);
}

/**
 * Delete multiple selected entries from Previous Apps in one request.
 *
 * Reads POST['apps'] (array of paths). Each path is realpath-checked to ensure
 * it lives under /boot/config/ before being unlinked. Calls postReturn().
 *
 * @return void
 */
function remove_multiApplications() {
	$apps = getPostArray("apps");
	if ( ! count($apps) ) {
		postReturn(["error"=>"No apps were in post when trying to remove multiple applications"]);
		return;
	}
	$error = "";
	foreach ($apps as $app) {
		if ( strpos(realpath($app),"/boot/config/") === false ) {
			$error = "Remove multiple apps: $app was not in /boot/config";
			break;
		}
		@unlink($app);
	}
	caDropInfoCache();
	if ( $error )
		postReturn(["error"=>$error]);
	else
		postReturn(["status"=>"ok"]);
}

/**
 * Return the unique set of categories present in the current displayed/search cache.
 *
 * @return void
 */
function getCategoriesPresent() {

	if ( is_file(CA_PATHS['community-templates-allSearchResults']) )
		$displayed = readJsonFile(CA_PATHS['community-templates-allSearchResults']);
	else
		$displayed = readJsonFile(CA_PATHS['community-templates-displayed']);

	$categories = [];
	foreach ($displayed['community'] as $template) {
		$cats = explode(" ",$template['Category']);
		foreach ($cats as $category) {
			if (strpos($category,":")) {
				$categories[] = explode(":",$category)[0].":";
			}
			$categories[] = $category;
		}
	}
	if (! empty($categories) ) {
		$categories[] = "repos";
		$categories[] = "All";
		/* Keep the dev+admin "Duplicates" menu item enabled alongside
		   Repositories. The item is only rendered into the DOM when the
		   same gate passes server-side, so listing the category here
		   doesn't leak its existence to non-admin sessions. */
		if (caIsAdmin()) {
			$categories[] = "duplicates";
		}
	}

	postReturn(array_values(array_unique($categories)));
}

/**
 * Add and remove favourite repositories.
 *
 * Reads the lists POST['add'] and POST['remove']. Favourites in neither list stay
 * as they are. With POST['sort'] the repositories on screen are sorted again, so the
 * page has to load them again. Returns whether the change was saved, and all favourites.
 *
 * @return void
 */
function changeFavourites() {

	$add = getPostArray("add");
	$remove = getPostArray("remove");
	foreach (array_merge($add, $remove) as $repository) {
		/* Each repository is one line of the file. */
		if ( ! is_string($repository) || trim($repository) === "" || preg_match('/[\r\n\0]/', $repository) ) {
			postReturn(["error"=>"Invalid repository"]);
			return;
		}
	}

	/* Without the favourites that are in the file, saving would delete them. */
	$text = is_file(CA_PATHS['favouriteRepos']) ? @file_get_contents(CA_PATHS['favouriteRepos']) : "";
	if ( $text === false ) {
		postReturn(['saved'=>false]);
		return;
	}

	$lines = "";
	foreach (array_unique(array_merge(array_diff(caFavouriteRepos($text), $remove), $add)) as $repository) {
		$lines .= "$repository\r\n";
	}
	$saved = ca_file_put_contents(CA_PATHS['favouriteRepos'], $lines) !== false;
	if ( $saved && getPost("sort",false) ) caSortDisplayedRepositories();
	postReturn(['saved'=>$saved, 'favourites'=>caFavouriteRepos()]);
}

/**
 * Return the favourite repositories.
 *
 * @return void
 */
function getFavourites() {

	postReturn(['favourites'=>caFavouriteRepos()]);
}

/**
 * Update the current sort order and resort every cached display JSON.
 *
 * Reads POST['sortOrder'], writes it via writeJsonFile() to
 * CA_PATHS['sortOrder'], then re-sorts the displayed / search / repository
 * caches and persists each. Mutates global $sortOrder.
 *
 * @return void
 */
function changeSortOrder() {
	global $sortOrder;

	require_once __DIR__ . '/get_content_helpers.php';

	$sortOrder = getPostArray("sortOrder");
	if ( empty($sortOrder['sortBy']) || empty($sortOrder['sortDir']) ) {
		postReturn(["error"=>"Invalid sort order"]);
		return;
	}
	writeJsonFile(CA_PATHS['sortOrder'],$sortOrder);

	if ( is_file(CA_PATHS['community-templates-displayed']) ) {
		$displayed = readJsonFile(CA_PATHS['community-templates-displayed']);
		GetContentHelpers::resortSearchSections($displayed);
		writeJsonFile(CA_PATHS['community-templates-displayed'],$displayed);
	}
	if ( is_file(CA_PATHS['community-templates-allSearchResults']) ) {
		$allSearchResults = readJsonFile(CA_PATHS['community-templates-allSearchResults']);
		GetContentHelpers::resortSearchSections($allSearchResults);
		writeJsonFile(CA_PATHS['community-templates-allSearchResults'],$allSearchResults);
	}
	if ( is_file(CA_PATHS['community-templates-catSearchResults']) ) {
		$catSearchResults = readJsonFile(CA_PATHS['community-templates-catSearchResults']);
		GetContentHelpers::resortSearchSections($catSearchResults);
		writeJsonFile(CA_PATHS['community-templates-catSearchResults'],$catSearchResults);
	}
	caSortDisplayedRepositories();
	postReturn(['status'=>"ok"]);
}
/**
 * Return the current sortBy/sortDir for the page when restoring UI state.
 *
 * Reads global $sortOrder.
 *
 * @return void
 */
function getSortOrder() {
	global $sortOrder;

	postReturn(["sortBy"=>$sortOrder['sortBy'],"sortDir"=>$sortOrder['sortDir']]);
}

/**
 * Reset sort to Name Up and persist it before the Apps page reload.
 *
 * Mutates global $sortOrder and writes CA_PATHS['sortOrder'].
 *
 * @return void
 */
function defaultSortOrder() {
	global $sortOrder;

	$sortOrder['sortBy'] = "Name";
	$sortOrder['sortDir'] = "Up";
	writeJsonFile(CA_PATHS['sortOrder'],$sortOrder);
	postReturn(['status'=>"ok"]);
}

/**
 * Return whether the home/startup screen flag file is present.
 *
 * @return void
 */
function onStartupScreen() {

	postReturn(['status'=>caStartupDisplayed()]);
}

/**
 * Convert a DockerHub search result into a dockerMan install XML file.
 *
 * Reads POST['repo'] (stable image identifier), looks up the cached search
 * result for extras, accepts an optional POST['hubDescription'] override
 * from the click handler, writes a per-request install XML under tempFiles,
 * and returns its path via postReturn(). Uses global $dockerManPaths.
 *
 * @return void
 */
function convert_docker() {
	global $dockerManPaths;

	/* DockerHub search results were previously keyed by per-page integer ID
	   (0..24) which reset every page — so a stale cached page combined with a
	   click on an earlier result would install the wrong container. We now
	   key by Repository ("user/repo" or "library/name"), which is stable. */
	$repo = trim((string)getPost("repo", ""));
	if ($repo === "") {
		postReturn(['error' => "convert_docker: missing repo"]);
		return;
	}
	if ( ! is_file(CA_PATHS['community-templates-info-full']) ) {
		postReturn(['feedPending' => true]);
		return;
	}

	$docker = caFindDockerHubResultByRepo($repo);

	$dockerfile = [];
	$dockerfile['Name'] = (string)($docker['Name'] ?? caDockerNameFromRepo($repo));
	/* Prefer the description on the card that was clicked, then the cached one.
	   It is read without getPost(), which decodes again and would damage any text
	   with a plus or percent sign. */
	$clientDescription = is_string($_POST['hubDescription'] ?? null) ? trim($_POST['hubDescription']) : "";
	$rawDescription = $clientDescription !== "" ? $clientDescription : (string)($docker['Description'] ?? "");
	$description = str_replace("&", "&amp;", $rawDescription);
	$dockerHubUrl = (string)($docker['DockerHub'] ?? caDockerHubUrlFromRepo($repo));
	$dockerfile['Description'] = $description."\n\nConverted By Community Applications   Always verify this template (and values)  against the support page for the container\n\n{$dockerHubUrl}";
	$dockerfile['Overview'] = $dockerfile['Description'];
	$dockerfile['Registry'] = $dockerHubUrl;
	$dockerfile['Repository'] = $repo;
	$dockerfile['BindTime'] = "true";
	$dockerfile['Privileged'] = "false";
	$dockerfile['Networking']['Mode'] = "bridge";

	/* Pull ports / volumes / env vars straight from the Docker Hub registry
	   instead of doing a test `docker pull` + inspect like the old
	   dockerConvert.php flow. Split `name:tag` from the Repository string —
	   default to `latest` when no tag is given. On any API failure (network,
	   404, rate limit) `caFetchDockerImageConfig()` returns null and we just
	   skip the Config block; the user can still install with empty defaults.

	   `caFetchDockerImageConfig` resolves `:latest` to the most-recently-
	   updated tag when the repo doesn't actually have a `latest`. Fold the
	   resolved tag back into `$dockerfile['Repository']` so dockerMan's
	   subsequent `docker pull` targets a real tag — without this the pull
	   would 404 on repos like `immcantation/test` that only ship `devel` /
	   `4.2.0` and have no `latest`. */
	$imageRefParts = explode(':', $repo, 2);
	$imageName     = $imageRefParts[0];
	$imageTag      = $imageRefParts[1] ?? 'latest';
	$resolvedTag   = '';
	$imageConfig   = caFetchDockerImageConfig($imageName, $imageTag, '', $resolvedTag);
	if (is_array($imageConfig)) {
		$dockerfile['Config']     = caBuildXmlConfigFromImageConfig($imageConfig);
		$dockerfile['Repository'] = $resolvedTag !== '' ? "$imageName:$resolvedTag" : $imageName;
	}

	// Pick a name that no saved template and no container has. dockerMan would replace that container.
	$takenNames = array_merge(scandir($dockerManPaths['templates-user']) ?: [], array_map(function($container) { return "my-{$container['Name']}.xml"; }, getAllInfo(true)));
	$takenNames = array_map('strtolower', $takenNames);
	while ( in_array(strtolower("my-{$dockerfile['Name']}.xml"), $takenNames, true) ) {
		$dockerfile['Name'] .= "-1";
	}

	$dockerXML = makeXML($dockerfile);
	if ( $dockerXML === false ) {
		postReturn(["error" => tr("Could not build the container XML (invalid characters in the template)")]);
		return;
	}

	/* Per-request output path so two concurrent convert_docker calls (e.g. two
	   tabs) don't clobber each other's redirect target. Sweeping happens in
	   scripts/dockerConvert.php — both endpoints write into the same dir. */
	$convertToken = bin2hex(random_bytes(8));
	$installXmlPath = CA_PATHS['tempFiles']."/dockerConvert_{$convertToken}.xml";
	ca_file_put_contents($installXmlPath, $dockerXML);
	/* Converting a Docker Hub image to a container ends the docker search it was
	   launched from, so clear the per-tab flag. Without this the Apps page reload
	   re-runs the docker search instead of showing the template results. */
	@unlink(CA_PATHS['dockerSearchActive']);
	caDropInfoCache();
	postReturn(['xml' => $installXmlPath]);
}

/**
 * Look up a DockerHub search result by Repository in the per-tab cache.
 *
 * The cache may not have the result if the page that contained it was evicted
 * by a more recent search; the caller is expected to fall back to derived
 * data when this returns null.
 *
 * @param  string  $repo
 * @return array<string,mixed>|null
 */
function caFindDockerHubResultByRepo(string $repo): ?array {
	if ($repo === "" || !is_file(CA_PATHS['dockerSearchResults'])) return null;
	$file = readJsonFile(CA_PATHS['dockerSearchResults']);
	$results = is_array($file) ? ($file['results'] ?? []) : [];
	foreach ($results as $r) {
		if (is_array($r) && (string)($r['Repository'] ?? '') === $repo) return $r;
	}
	return null;
}

/**
 * Last path segment of a Docker repo string (image name without registry prefix handling).
 *
 * @param  string  $repo
 * @return string
 */
function caDockerNameFromRepo(string $repo): string {
	$parts = explode('/', $repo);
	return (string)end($parts);
}

/**
 * Public Docker Hub URL for a namespace/image repository string.
 *
 * Official library images ("library/foo" or unscoped "foo") use the
 * /_/{name}/ path; everything else uses /r/{namespace}/{image}/.
 *
 * @param  string  $repo
 * @return string
 */
function caDockerHubUrlFromRepo(string $repo): string {
	if (strpos($repo, '/') === false || strpos($repo, 'library/') === 0) {
		$name = caDockerNameFromRepo($repo);
		return "https://hub.docker.com/_/{$name}/";
	}
	return "https://hub.docker.com/r/{$repo}/";
}

/**
 * Search Docker Hub for containers matching the user's filter and render results.
 *
 * Reads POST filter/page, hits the v1 registry search API, caches results to
 * CA_PATHS['dockerSearchResults'], and posts the rendered HTML. Side effects
 * include touching the search-active flag and unlinking caches on no-match.
 *
 * @return void
 */
function search_dockerhub() {

	$filter     = getPost("filter","");
	/* Docker Hub search returns a single page of the top 100 matches - no
	   pagination. A vague query yields thousands of near-identical hits; trusting
	   Docker Hub's ranking for the first 100 and nudging the user to refine beats
	   endless scrolling. */
	$pageNumber = 1;
	$rawFilter  = trim((string)$filter);   // for the "hide Similar when name == query" check

	$filter = str_replace(" ","%20",$filter);
	$filter = str_replace("/","%20",$filter);
	/* Docker Hub v2 search/repositories endpoint: real page/page_size pagination
	   and an honest total `count`, unlike the deprecated v1 endpoint which 500'd
	   on deep pages. Browser User-Agent + 30s timeout — the API throttles bare
	   (curl-default-UA) requests, and the timeout means a slow page fails clean. */
	$pageSize = 100;
	$jsonPage = download_url(
		"https://hub.docker.com/v2/search/repositories/?query=$filter&page=$pageNumber&page_size=$pageSize",
		"",
		30,
		"Mozilla/5.0 (X11; Linux x86_64) CommunityApplications"
	);
	$pageresults = json_decode((string)$jsonPage, true);

	/* Fetch failed / unparseable / no results / page past the end → graceful
	   empty, never a 500. */
	$num_results = is_array($pageresults) ? (int)($pageresults['count'] ?? 0) : 0;
	if ($num_results === 0 || empty($pageresults['results'])) {
		$o['display'] = "<div class='ca_NoDockerAppsFound'>".tr("No Matching Applications Found On Docker Hub")."</div>";
		$o['script'] = "$('#dockerSearch').hide();";
		postReturn($o);
		@unlink(CA_PATHS['dockerSearchResults']);
		@unlink(CA_PATHS['dockerSearchActive']);
		return;
	}
	$num_pages = (int)ceil($num_results / $pageSize);

	touch(CA_PATHS['dockerSearchActive']);
	$i = 0;
	foreach ($pageresults['results'] as $result) {
		unset($o);
		/* v2 field names differ from v1: repo_name / short_description, and there
		   is no is_trusted. */
		$repoName = (string)($result['repo_name'] ?? "");
		$details  = explode("/", $repoName);
		$o['IconFA'] = "docker";
		$o['Repository'] = $repoName;
		$o['Author'] = $details[0] ?? "";
		$o['Name'] = $details[1] ?? "";
		$o['Description'] = $result['short_description'] ?? "";
		$o['Automated'] = $result['is_automated'] ?? false;
		$o['Stars'] = $result['star_count'] ?? 0;
		$o['Official'] = $result['is_official'] ?? false;
		$o['Trusted'] = false;
		if ( $o['Official'] ) {
			$o['DockerHub'] = "https://hub.docker.com/_/".$repoName."/";
			$o['Name'] = $o['Author'];
		} else
			$o['DockerHub'] = "https://hub.docker.com/r/".$repoName."/";

		$o['ID'] = $i;
		$searchName = str_replace("docker-","",$o['Name']);
		$searchName = str_replace("-docker","",$searchName);

		$dockerResults[$i] = addMissingVars($o);
		$i=++$i;
	}
	/* This handler now only ever fetches the top-100 first page (the
	   docker-hub-search pagination redesign earlier in this PR), so the
	   cached `num_pages` / `num_results` must reflect the page we actually
	   shipped — not Docker Hub's full hit count, which would still let
	   downstream paginators try to render pages we never fetched. Stash
	   Hub's global totals under `upstream_*` for any UI that wants to
	   surface "showing 100 of N matches" hints. */
	$dockerFile['num_pages']           = 1;
	$dockerFile['num_results']         = count($dockerResults);
	$dockerFile['upstream_num_pages']  = $num_pages;
	$dockerFile['upstream_num_results']= $num_results;
	$dockerFile['page_number']         = $pageNumber;
	$dockerFile['filter']              = $rawFilter;
	$dockerFile['results']             = $dockerResults;

	writeJsonFile(CA_PATHS['dockerSearchResults'],$dockerFile);
	postReturn(['display_data'=>displaySearchResults($pageNumber, true)]);
}

/**
 * Render just the single CA template with the posted TemplateURL, for a deep
 * link or the Show in Apps button of a Docker Hub result. Mirrors get_content
 * render path (writes community-templates-displayed, then display_apps) but
 * scoped to one template.
 *
 * @return void
 */
function showInApps() {
	clearstatcache();
	if ( !is_file(CA_PATHS['community-templates-info']) || empty($GLOBALS['templates']) ) {
		postReturn(['script' => "caShowFatalReloadBanner(tr('An error occurred. Click anywhere to reload the page.'));"]);
		return;
	}
	$templateURL = (string)getPost("templateURL", "");
	/* Case insensitive match so the deep link is forgiving of case differences
	   in the TemplateURL. */
	$index = $templateURL !== "" ? searchArray($GLOBALS['templates'], 'TemplateURL', $templateURL, 0, true) : false;
	/* Mirror get_content's duplicates branch: clear every competing display
	   cache up front so the follow-up getCategoriesPresent (the menu refresh)
	   keys off the file written below and never a stale prior view, whether or
	   not a match was found. */
	@unlink(CA_PATHS['repositoriesDisplayed']);
	@unlink(CA_PATHS['community-templates-allSearchResults']);
	@unlink(CA_PATHS['community-templates-catSearchResults']);
	@unlink(CA_PATHS['dockerSearchActive']);
	@unlink(CA_PATHS['startupDisplayed']);
	if ($index === false) {
		/* No match: write an empty displayed file so getCategoriesPresent
		   returns nothing and the category menu ends up fully disabled, the
		   same as a zero result search, rather than re-enabling the prior
		   view's categories. */
		$displayed = ['community' => []];
		writeJsonFile(CA_PATHS['community-templates-displayed'], $displayed);
		postReturn(['display_data' => ["header"=>"<div class='ca_NoAppsFound'>".tr("No Matching Applications Found")."</div>", "cards"=>[], "scripts"=>"", "totalApps"=>0, "pageNumber"=>1]]);
		return;
	}
	$displayed = ['community' => [$GLOBALS['templates'][$index]]];
	writeJsonFile(CA_PATHS['community-templates-displayed'], $displayed);
	/* Return the Name too so a TemplateURL deep link (which has no Name on the
	   client) can show the friendly Name in the search box. */
	postReturn([
		'display_data' => display_apps(1, false, false, true),
		'name'         => (string)($GLOBALS['templates'][$index]['Name'] ?? "")
	]);
}

/**
 * Look up a container tag's last update or image build date.
 *
 * Docker Hub uses its tag metadata. Other registries use the selected tag's
 * OCI config creation timestamp; unavailable metadata leaves the feed date.
 *
 * @param int|string $ID Template ID.
 * @return string|array|null Formatted date, label/date pair, or feed fallback.
 */
function getLastUpdate($ID) {
	$count = 0;
	while ( $count < 5 ) {
		$templates = &$GLOBALS['templates'];
		if ( $templates ) break;
		sleep(1); // Keep trying in case of a collision between reading and writing.
		$count++;
	}
	$index = searchArray($templates, "ID", $ID);
	if ( $index === false ) return "Unknown";

	$app = $templates[$index];
	if ( ($app['PluginURL'] ?? null) || ($app['LanguageURL'] ?? null) ) return;
	$repository = $app['Repository'] ?? '';
	$first = explode('/', $repository, 2)[0];
	$dockerHubHosts = ['docker.io', 'index.docker.io', 'registry-1.docker.io', 'registry.hub.docker.com', 'hub.docker.com'];
	if ( strpos($repository, '/') !== false && (strpos($first, '.') !== false || strpos($first, ':') !== false) && ! in_array($first, $dockerHubHosts, true) ) {
		$built = caRegistryImageBuiltAt($repository);
		if ( ! $built ) return null; // Keep the feed date when lookup or metadata is unavailable.
		if ( $built['status'] === 'invalid' )
			return ['date' => tr('Unknown Time Format'), 'label' => tr('Image built:')];
		return ['date' => tr(date('M j, Y', $built['time']), 0), 'label' => tr('Image built:')];
	}

	$regs = preg_replace('#^(?:docker\.io|index\.docker\.io|registry-1\.docker\.io|registry\.hub\.docker\.com|hub\.docker\.com)/#', '', $repository);
	$reg = explode(':', $regs, 2);
	$tag = $reg[1] ?? 'latest';
	if ( ! preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,127}$/', $tag) ) return null;
	if ( strpos($reg[0], '/') === false ) $reg[0] = "library/{$reg[0]}";
	if ( ! preg_match('#^[a-zA-Z0-9._-]+/[a-zA-Z0-9._-]+$#', $reg[0]) ) return null;

	$hubURL = "https://registry.hub.docker.com/v2/repositories/{$reg[0]}/tags/".rawurlencode($tag);
	for ( $count = 0; $count < 5; $count++ ) {
		$reply = download_url($hubURL);
		if ( ! $reply ) {
			sleep(1);
			continue;
		}
		$json = json_decode($reply, true);
		$updated = strtotime($json['last_updated'] ?? '');
		return $updated ? tr(date('M j, Y', $updated), 0) : null;
	}
	return null;
}

/**
 * Update the persisted "max per page" preference when it differs from current value.
 *
 * Mutates $GLOBALS['caSettings']['maxPerPage'] and writes to CA_PATHS['pluginSettings'].
 *
 * @param  int|string  $max
 * @return void
 */
function changeMax($max) {
	if ( $max !== $GLOBALS['caSettings']['maxPerPage'] ) {
		$GLOBALS['caSettings']['maxPerPage'] = $max;
		write_ini_file(CA_PATHS['pluginSettings'],$GLOBALS['caSettings']);
	}
}

/**
 * Return the list of orphaned Docker images for the Action Centre.
 *
 * @return void
 */
function getOrphanedImages() {
	require_once __DIR__ . '/orphaned_images.php';

	postReturn(OrphanedImages::display());
}

/**
 * Hide the orphaned image in POST['image'] from the Action Centre, and return the new list.
 *
 * @return void
 */
function keepOrphanedImage() {
	require_once __DIR__ . '/orphaned_images.php';

	OrphanedImages::keep(getPost("image",""));
	postReturn(OrphanedImages::display());
}

/**
 * List the kept orphaned images again, and return the new list.
 *
 * @return void
 */
function showKeptImages() {
	require_once __DIR__ . '/orphaned_images.php';

	OrphanedImages::showKept();
	postReturn(OrphanedImages::display());
}

/**
 * Clear the list of kept orphaned images, and return the new list of orphaned images.
 *
 * @return void
 */
function clearKeptImages() {
	require_once __DIR__ . '/orphaned_images.php';

	OrphanedImages::clearKept();
	postReturn(OrphanedImages::display());
}

/**
 * Remove the orphaned image in POST['image'].
 *
 * One image per request, because removing a large one can take a while.
 *
 * @return void
 */
function removeOrphanedImage() {
	require_once __DIR__ . '/orphaned_images.php';

	$result = OrphanedImages::remove(getPost("image",""));
	postReturn($result === true ? ['status'=>"ok"] : ['status'=>"failed",'message'=>$result]);
}

/**
 * Decide whether the Action Centre badge should be shown for the user.
 *
 * Waits for any in-flight update / template download to finish, then runs
 * previous_apps(true) which checks for updates/deprecated/blacklisted installed
 * apps, and for orphaned Docker images. Calls postReturn() with "action"/"noaction".
 *
 * @return void
 */
function enableActionCentre() {

# wait til check for updates is finished
	for ( $i=0;$i<100;$i++ ) {
		if ( is_file(CA_PATHS['updateRunning']) && file_exists("/proc/".@file_get_contents(CA_PATHS['updateRunning'])) ) {
			debug("Action Centre sleeping -> update running");
			sleep(5);
			clearstatcache();
		}
		else break;
	}
	if ( $i >= 100 ) {
		debug("Something went wrong.  EnableActionCentre ran longer than 500 seconds");
		postReturn(['status'=>"noaction"]);
		return;
	}
# wait til templates are downloaded
	for ( $i=0;$i<100;$i++ ) {
		if ( ! is_file(CA_PATHS['haveTemplates']) ) {
			debug("Action Centre sleeping - no templates yet");
			clearstatcache();
			sleep(5);
		} else {
			debug("action centre: have templates");
			break;
		}
	}
	if ( $i >= 100 ) {
		debug("Something went wrong.  EnableActionCentre ran longer than 500 seconds");
		postReturn(['status'=>"noaction"]);
		return;
	}
	$displayed = previous_apps(true);

	/*
	$file = readJsonFile(CA_PATHS['community-templates-info']);
	$extraBlacklist = readJsonFile(CA_PATHS['extraBlacklist']);
	$extraDeprecated = readJsonFile(CA_PATHS['extraDeprecated']);

	if ( caIsDockerRunning() ) {
		$dockerUpdateStatus = readJsonFile(CA_PATHS['dockerUpdateStatus']);
	} else {
		$dockerUpdateStatus = [];
	}

	$info = getAllInfo();
# $info contains all installed containers
# now correlate that to a template;
# this section handles containers that have not been renamed from the appfeed
	if ( caIsDockerRunning() ) {
		$all_files = glob(CA_PATHS['dockerManTemplates']."/*.xml");
		$all_files = $all_files ?: [];
		foreach ($all_files as $xmlfile) {
			$o = readXmlFile($xmlfile);
			if ( ! $o ) continue;

			$runningflag = false;
			foreach ($info as $installedDocker) {
				if ( $installedDocker['Name'] == $o['Name'] ) {
					if ( startsWith(str_replace("library/","",$installedDocker['Image']), $o['Repository']) || startsWith($installedDocker['Image'],$o['Repository'])  ) {
						$runningflag = true;
						$searchResult = searchArray($file,'Repository',$o['Repository']);
						if ( $searchResult === false) {
							$searchResult = searchArray($file,'Repository',explode(":",$o['Repository'])[0]);
						}
						if ( $searchResult !== false )
							$o = $file[$searchResult];

						if ( $searchResult === false ) {
							$runningFlag = true;
							if ( $extraBlacklist[$o['Repository']] ?? false ) {
								$o['Blacklist'] = true;
							}
							if ( $extraDeprecated[$o['Repository']] ?? false ) {
								$o['Deprecated'] = true;
							}
						}
						break;
					}
				}
			}
			if ( $runningflag ) {
				$tmpRepo = strpos($o['Repository'],":") ? $o['Repository'] : $o['Repository'].":latest";
				$tmpRepo = strpos($tmpRepo,"/") ? $tmpRepo : "library/$tmpRepo";
				if ( $tmpRepo ) {
					if ( isset($dockerUpdateStatus[$tmpRepo]['status']) && $dockerUpdateStatus[$tmpRepo]['status'] == "false" )
						$o['actionCentre'] = true;
				}
				if ( ! $o['Blacklist'] && ! $o['Deprecated'] ) {
					if ( isset($extraBlacklist[$o['Repository']]) ) {
						$o['Blacklist'] = true;
					}
					if ( isset($extraDeprecated[$o['Repository']]) ) {
						$o['Deprecated'] = true;
					}
				}

				if ( !($o['Blacklist']??false) && !($o['Deprecated']??false) && !($o['actionCentre']??false)  )
					continue;

				$displayed[] = $o;
				break;
			}
		}
	}
# Now work on plugins
	foreach ($file as $template) {
		if ( ! ($template['Plugin']??null) ) continue;

		if ( $template['Name'] == "Community Applications" )
			continue;

		$filename = pathinfo($template['Repository'],PATHINFO_BASENAME);

		if ( checkInstalledPlugin($template) ) {
			$template['InstallPath'] = "/var/log/plugins/$filename";
			$template['Uninstall'] = true;
			if ( plugin("pluginURL","/var/log/plugins/$filename") !== $template['PluginURL'] )
				continue;

			$installedVersion = plugin("version","/var/log/plugins/$filename");
			if ( ( strcmp($installedVersion,$template['pluginVersion']) < 0 || ($template['UpdateAvailable']??null) ) ) {
				$template['actionCentre'] = true;
			}
			if ( ! ($template['actionCentre']??null) && is_file("/tmp/plugins/$filename") ) {
				if ( strcmp($installedVersion,plugin("version","/tmp/plugins/$filename")) < 0 )
					$template['actionCentre'] = true;
			}

			if ( !$template['Blacklist'] && !$template['Deprecated'] && $template['Compatible'] && !($template['actionCentre']??null) )
				continue;
			$displayed[] = $template;
			break;
		}
	}
	$installedLanguages = array_diff(scandir(CA_PATHS['languageInstalled']),[".","..","en_US"]);
	foreach ($installedLanguages as $language) {
		$index = searchArray($file,"LanguagePack",$language);
		if ( $index !== false ) {
			$tmpL = $file[$index];
			$tmpL['Uninstall'] = true;

			if ( !languageCheck($tmpL) )
				continue;

			$displayed[] = $tmpL;
			break;
		}
	}
*/
	if ( $displayed ) {
		debug("action center enabled");
		postReturn(['status'=>"action"]);
	} else {
		debug("action centre disabled");
		postReturn(['status'=>"noaction"]);
	}
}

/**
 * Verify that a template's "Requires" file exists on the running system.
 *
 * Reads POST['requires']; returns met=true when the field is empty or the
 * referenced path is a file.
 *
 * @return void
 */
function checkRequirements() {
	$requiresFile = getPost("requires","");
	if (! $requiresFile || ($requiresFile && is_file($requiresFile) ) ) {
		postReturn(['met'=>true]);
	} else {
		postReturn(['met'=>""]);
	}
}

/**
 * Touch sentinel files under pluginPending/ for each plugin pending install.
 *
 * Reads POST['plugin'] (*-delimited list of plugin URLs). Only triggers when
 * 2+ plugins are queued, since single plugins don't need coordination.
 *
 * @return void
 */
function saveMultiPluginPending() {

	$plugin = getPost("plugin","");
	$plugins = array_filter(explode("*",$plugin));
	if ( count($plugins) > 1 ) {
		exec("mkdir -p ".escapeshellarg(CA_PATHS['pluginPending']));
		foreach ($plugins as $plg) {
			if (! $plg ) continue;
			$pluginName = basename($plg);
			touch(CA_PATHS['pluginPending'].$pluginName);
		}
	}
	postReturn(['status'=>'ok']);
}

/**
 * Remove the sentinel files of saveMultiPluginPending() when the install was canceled before it started.
 *
 * Reads POST['plugin'] (*-delimited list of plugin URLs).
 *
 * @return void
 */
function clearMultiPluginPending() {

	foreach (array_filter(explode("*",getPost("plugin",""))) as $plg) {
		$pluginName = basename($plg);
		if ( is_file(CA_PATHS['pluginPending'].$pluginName) ) {
			@unlink(CA_PATHS['pluginPending'].$pluginName);
		}
	}
	postReturn(['status'=>'ok']);
}

/**
 * Lazily download the appfeed statistics JSON (no-op when already cached).
 *
 * Writes CA_PATHS['statistics'] via download_json() when missing.
 *
 * @return void
 */
function downloadStatistics() {

	if ( ! is_file(CA_PATHS['statistics']) )
		download_json(CA_PATHS['statisticsURL'],CA_PATHS['statistics']);
}

/**
 * Report whether a specific plugin's install/update is already in progress.
 *
 * Checks for a basename sentinel inside CA_PATHS['pluginPending']. The caller
 * passes whatever it has (a .plg URL, /var/log/plugins/foo.plg path, etc);
 * basename normalizes them all to "foo.plg". If no path is provided the answer
 * is "not in progress" (we can't lock against an unknown). Clears the stat
 * cache for the flag path so long-lived FPM workers see fresh state.
 *
 * @return void
 */
function checkPluginInProgress() {

	$pluginPath = trim((string)getPost("pluginPath",""));
	if ($pluginPath === "") {
		postReturn(['inProgress' => ""]);
		return;
	}
	$pluginName = basename($pluginPath);
	if ($pluginName === "" || $pluginName === "." || $pluginName === "..") {
		postReturn(['inProgress' => ""]);
		return;
	}
	$flag = rtrim(CA_PATHS['pluginPending'], "/") . "/" . $pluginName;
	/* PHP caches stat results within a process; on a long-lived FPM worker the
	   cached state from an earlier request can be stale (an install script in
	   another process may have created or removed this flag in the meantime).
	   Targeted clearstatcache() forces a fresh fs lookup for just this path. */
	clearstatcache(true, $flag);
	postReturn(['inProgress' => is_file($flag) ? "$flag" : ""]);
}


/**
 * Log client-side JavaScript errors posted from the browser (no-op return path).
 *
 * @return void
 */
function javascriptError() {
	return;

	debug("******* ERROR **********\n".print_r($_POST,true));
}

?>
