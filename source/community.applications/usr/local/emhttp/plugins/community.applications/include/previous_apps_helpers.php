<?php

/**
 * Helpers for the "Previously Installed" / installed-apps views in Community Applications.
 *
 * Resolves installed Docker templates, filters, update status, and clears
 * related per-tab caches when the user changes installed-app filters.
 */
class PreviousAppsHelpers {
	/**
	 * Strip a Docker image tag without breaking registry ports
	 * (`registry:5000/ns/app:latest` to `registry:5000/ns/app`; tag colon is after last `/`).
	 */
	private static function stripImageTag(string $repository): string {
		$lastSlash = strrpos($repository, "/");
		$lastColon = strrpos($repository, ":");
		if ($lastColon === false) return $repository;
		if ($lastSlash !== false && $lastColon < $lastSlash) return $repository;
		return substr($repository, 0, $lastColon);
	}

	/**
	 * Add the tag that Docker uses for an image without one.
	 */
	private static function addDefaultTag(string $repository): string {
		return self::stripImageTag($repository) === $repository ? "$repository:latest" : $repository;
	}

	/**
	 * Find the app that a branch belongs to. A branch has only a part of the list of branches.
	 *
	 * @param array<int, array<string, mixed>> $templates Application feed
	 * @param int $index Index in $templates of an app or a branch
	 * @return int Index of the app, which is the same index when it is not a branch
	 */
	private static function findAppOfBranch($templates, $index) {
		if ( ! ($templates[$index]['BranchName'] ?? false) ) {
			return $index;
		}
		foreach ($templates as $appIndex => $appTemplate) {
			if ( ! ($appTemplate['BranchName'] ?? false) && in_array($templates[$index]['ID'], $appTemplate['BranchID'] ?? []) ) {
				return $appIndex;
			}
		}
		return $index;
	}

	/**
	 * Find the app of a user template in the feed: by its template URL, then by its exact image,
	 * then by its image without the tag, then by its image with any tag.
	 *
	 * Different apps can have one image and differ only by the tag, such as the SteamCMD games.
	 * The image with any tag therefore counts only when it leads to one app.
	 *
	 * @param array<string, mixed> $userTemplate
	 * @param array<int, array<string, mixed>> $templates Application feed
	 * @return int|false Index in $templates
	 */
	private static function findInFeed($userTemplate, $templates) {
		$search = ($userTemplate['TemplateURL'] ?? false) ? searchArray($templates,'TemplateURL',$userTemplate['TemplateURL']) : false;
		if ( $search === false ) {
			// A saved template can be without an image. The plugins in the feed have none either.
			if ( ! is_string($userTemplate['Repository'] ?? null) || $userTemplate['Repository'] === "" ) {
				return false;
			}
			$search = searchArray($templates,'Repository',$userTemplate['Repository']);
		}
		if ( $search === false ) {
			$testRepo = self::stripImageTag($userTemplate['Repository']);
			$search = searchArray($templates,'Repository',$testRepo);
		}
		if ( $search === false ) {
			foreach ($templates as $index => $appTemplate) {
				/* Match the catalog repo (sans tag) against $testRepo exactly —
				   prefix matching previously let `space/foo` match against
				   `space/foobar` and copy the wrong template's metadata. */
				if ( self::stripImageTag($appTemplate['Repository'] ?? "") !== $testRepo ) {
					continue;
				}
				$app = self::findAppOfBranch($templates, $index);
				if ( $search === false ) {
					$search = $app;
				} elseif ( $app !== $search && ( ! ($templates[$app]['TemplateURL'] ?? false) || $templates[$app]['TemplateURL'] !== ($templates[$search]['TemplateURL'] ?? null) ) ) {
					return false;
				}
			}
		}

		return $search === false ? false : self::findAppOfBranch($templates, $search);
	}

	/**
	 * Remove per-tab JSON caches used when switching Previous Apps filters.
	 */
	public static function clearPreviousAppsCaches() {
		$paths = [
			'community-templates-allSearchResults',
			'community-templates-catSearchResults',
			'repositoriesDisplayed',
			'startupDisplayed',
			'dockerSearchActive'
		];

		foreach ($paths as $pathKey) {
			if ( isset(CA_PATHS[$pathKey]) ) {
				@unlink(CA_PATHS[$pathKey]);
			}
		}
	}

	/**
	 * Build installed/filter tuple from POST or Action Centre mode; clears caches when using POST filters.
	 *
	 * @param bool $enableActionCentre When true, force installed=action with empty filter
	 * @return array{installed: string, filter: string}
	 */
	public static function resolvePreviousAppsContext($enableActionCentre) {
		if ( $enableActionCentre ) {
			return ['installed' => "action", 'filter' => ""];
		}

		$installed = getPost("installed","");
		$filter = getPost("filter","");
		self::clearPreviousAppsCaches();

		return ['installed' => $installed, 'filter' => $filter];
	}

	/**
	 * Load Unraid docker update-status JSON, or empty array when Docker is off or file is unusable.
	 *
	 * @param bool $dockerRunning From caIsDockerRunning()
	 * @return array<string, mixed>
	 */
	public static function loadDockerUpdateStatus($dockerRunning) {
		if ( ! $dockerRunning ) {
			return [];
		}

		$status = readJsonFile(CA_PATHS['dockerUpdateStatus']);

		/* json_decode() can return scalars (e.g. a top-level string/number) for
		   malformed cache files, so guard against non-array before indexing. */
		return is_array($status) ? $status : [];
	}

	/**
	 * Build the Docker section of Previous Apps (installed vs legacy) from user templates XML.
	 *
	 * @param bool $dockerRunning
	 * @param string $installed POST filter: "true", "action", etc.
	 * @param string $filter "docker" or empty for docker section
	 * @param array<int, array<string, mixed>> $info Running containers from getAllInfo()/Docker
	 * @param int $updateCount Incremented when Action Centre marks updates
	 * @param array<int, array<string, mixed>> $templates Application feed
	 * @param array<string, mixed> $extraBlacklist Moderation map
	 * @param array<string, mixed> $extraDeprecated Moderation map
	 * @param array<string, mixed> $dockerUpdateStatus Per-repo update flags from Unraid
	 * @return list<array<string, mixed>>
	 */
	public static function collectDockerApplications($dockerRunning, $installed, $filter, $info, &$updateCount, $templates, $extraBlacklist, $extraDeprecated, $dockerUpdateStatus) {
		if ( ! $dockerRunning ) {
			return [];
		}

		if ( $filter && $filter !== "docker" ) {
			return [];
		}

		$allFiles = glob(CA_PATHS['dockerManTemplates']."/*.xml") ?: [];
		$isActionCentre = ($installed === "action");

		if ( $installed === "true" || $isActionCentre ) {
			return self::collectInstalledDockerApplications($allFiles, $info, $templates, $dockerUpdateStatus, $extraBlacklist, $extraDeprecated, $isActionCentre, $updateCount);
		}

		return self::collectLegacyDockerApplications($allFiles, $info, $templates, $extraBlacklist, $extraDeprecated);
	}

	/**
	 * Build the plugins (and language packs) section for Previous Apps.
	 *
	 * @param string $installed Same semantics as Docker branch ("true", "action", …)
	 * @param string $filter Must be empty or "plugins" to return rows
	 * @param array<int, array<string, mixed>> $templates Application feed
	 * @param int $updateCount Action Centre counter (by ref)
	 * @return list<array<string, mixed>>
	 */
	public static function collectPluginApplications($installed, $filter, $templates, &$updateCount) {
		if ( $filter && $filter !== "plugins" ) {
			return [];
		}

		$isActionCentre = ($installed === "action");

		if ( $installed === "true" || $isActionCentre ) {
			return self::collectInstalledPluginApplications($templates, $isActionCentre, $updateCount);
		}

		return self::collectLegacyPluginApplications($templates);
	}

	/**
	 * Set the moderation flags of the branch that the user has. A branch can have other flags than its
	 * app, and the details in $template are those of the app.
	 *
	 * @param array<string, mixed> $template The app, with the details from the feed when it is in the feed
	 * @param string|null $repository Image in the template that it was installed from
	 * @param array<int, array<string, mixed>> $templates Application feed
	 * @return array<string, mixed>
	 */
	private static function setBranchFlags($template, $repository, $templates) {
		// A saved template that is not in the feed can have anything here.
		$branchIDs = $template['BranchID'] ?? null;
		if ( ! is_array($branchIDs) || ! is_string($repository) || $repository === "" ) {
			return $template;
		}

		$image = self::addDefaultTag($repository);
		foreach ($templates as $appTemplate) {
			$appImage = $appTemplate['Repository'] ?? null;
			if ( ! is_string($appImage) || self::addDefaultTag($appImage) !== $image ) {
				continue;
			}
			// A branch can have the image of its app, which comes first in the feed. The app keeps its flags.
			if ( ! ($appTemplate['BranchName'] ?? false) && ($appTemplate['BranchID'] ?? false) === $branchIDs ) {
				return $template;
			}
			if ( in_array($appTemplate['ID'], $branchIDs) ) {
				// The feed can have these as text for a branch. CABlacklist is from the moderators and wins.
				$template['Blacklist'] = ($appTemplate['CABlacklist'] ?? false) || filter_var($appTemplate['Blacklist'] ?? false, FILTER_VALIDATE_BOOLEAN);
				$template['Deprecated'] = filter_var($appTemplate['Deprecated'] ?? false, FILTER_VALIDATE_BOOLEAN);
				$template['ModeratorComment'] = $appTemplate['ModeratorComment'] ?? null;
				return $template;
			}
		}

		return $template;
	}

	/**
	 * Set the moderation flags: from the feed for an app that is in it, else from the moderation lists.
	 *
	 * An app in the feed has flags of its own, and it can share its image with a deprecated app. It is
	 * in the feed when its template URL or its exact image is. The image with another tag can be another
	 * app, so the lists replace its flags. Without an entry on a list they stay: the user can have changed
	 * the tag, and a real warning must not be lost.
	 *
	 * @param array<string, mixed> $template The app, which can have the details of a similar app in the feed
	 * @param array<string, mixed> $userTemplate The template it was installed from
	 * @param array<int, array<string, mixed>> $templates Application feed
	 * @param array<string, mixed> $extraBlacklist Moderation overrides by repo
	 * @param array<string, mixed> $extraDeprecated Moderation overrides by repo
	 * @return array<string, mixed>
	 */
	private static function setModerationFlags($template, $userTemplate, $templates, $extraBlacklist, $extraDeprecated) {
		$repository = $userTemplate['Repository'];
		$template = self::setBranchFlags($template, $repository, $templates);
		if ( searchArray($templates,'Repository',$repository) !== false ) {
			return $template;
		}

		// The app can have moved to another image.
		if ( ($userTemplate['TemplateURL'] ?? false) && searchArray($templates,'TemplateURL',$userTemplate['TemplateURL']) !== false ) {
			return $template;
		}

		$blacklisted = $extraBlacklist[$repository] ?? false;
		$deprecated = $extraDeprecated[$repository] ?? false;
		if ( ! $blacklisted && ! $deprecated ) {
			return $template;
		}

		/* Set both flags: the details of a similar app include the flags of that app. */
		$template['Blacklist'] = (bool)$blacklisted;
		$template['Deprecated'] = (bool)$deprecated;
		$template['ModeratorComment'] = $deprecated ?: $blacklisted;

		return $template;
	}

	/**
	 * Map running containers to feed templates for "installed" Previous Apps, including Action Centre updates.
	 *
	 * @param list<string> $allFiles Paths to user template XML under dockerMan templates-user
	 * @param array<int, array<string, mixed>> $info Running containers from DockerTemplates/getAllInfo
	 * @param array<int, array<string, mixed>> $templates Application feed
	 * @param array<string, mixed> $dockerUpdateStatus Unraid dockerMan update JSON
	 * @param array<string, mixed> $extraBlacklist Moderation overrides by repo
	 * @param array<string, mixed> $extraDeprecated Moderation overrides by repo
	 * @param bool $isActionCentre Whether to emit action-centre-only rows
	 * @param int $updateCount Incremented when updates are flagged
	 * @return list<array<string, mixed>>
	 */
	private static function collectInstalledDockerApplications($allFiles, $info, $templates, $dockerUpdateStatus, $extraBlacklist, $extraDeprecated, $isActionCentre, &$updateCount) {
		$displayed = [];

		foreach ($allFiles as $xmlfile) {
			$template = readXmlFile($xmlfile);
			if ( ! $template ) {
				continue;
			}

			$template['Overview'] = fixDescription($template['Overview']);
			$template['Description'] = $template['Overview'];
			$template['CardDescription'] = $template['Overview'];
			$template['InstallPath'] = $xmlfile;
			$template['UnknownCompatible'] = true;

			$containerID = false;
			$isRunning = false;
			$userTemplate = $template;

			foreach ($info as $installedDocker) {
				if ( $installedDocker['Name'] != $template['Name'] ) {
					continue;
				}

				if ( ! startsWith(str_replace("library/","",$installedDocker['Image']), $template['Repository']) && ! startsWith($installedDocker['Image'],$template['Repository']) ) {
					continue;
				}

				$isRunning = true;
				$runningImage = $installedDocker['Image'];
				$searchResult = self::findInFeed($template, $templates);
				if ( $searchResult !== false ) {
					$tempPath = $template['InstallPath'];
					$containerID = $templates[$searchResult]['ID'];
					$tmpOvr = $template['Overview'];
					$template = $templates[$searchResult];
					$template['Name'] = $installedDocker['Name'];
					$template['Overview'] = $tmpOvr;
					$template['CardDescription'] = $tmpOvr;
					$template['InstallPath'] = $tempPath;
					$template['SortName'] = str_replace("-"," ",$template['Name']);
					$template['Repository'] = $runningImage;
				}

				break;
			}

			if ( ! $isRunning ) {
				continue;
			}

			$template['Uninstall'] = true;
			$template['ID'] = $containerID;
			$template = self::setModerationFlags($template, $userTemplate, $templates, $extraBlacklist, $extraDeprecated);

			if ( $isActionCentre ) {
				/* Unraid stores the update status by the image and tag that the container
				   runs. The feed can list the app with another tag, or without one. */
				$status = $dockerUpdateStatus[$runningImage]['status'] ?? null;
				if ( $status === "false" || $status === false ) {
					$template['actionCentre'] = true;
					$template['UpdateAvailable'] = true;
					$updateCount++;
				}

				if ( ! ($template['Blacklist'] ?? false) && ! ($template['Deprecated'] ?? false) && ! ($template['actionCentre'] ?? null) ) {
					continue;
				}
			}

			if ( $isActionCentre ) {
				$template['actionCentre'] = true;
			}

			$displayed[] = $template;
		}

		return $displayed;
	}

	/**
	 * Previous Apps "not running" path: user XML merged with feed metadata, excluding running containers.
	 *
	 * @param list<string> $allFiles
	 * @param array<string, mixed> $extraBlacklist Moderation overrides by repo
	 * @param array<string, mixed> $extraDeprecated Moderation overrides by repo
	 * @return list<array<string, mixed>>
	 */
	private static function collectLegacyDockerApplications($allFiles, $info, $templates, $extraBlacklist, $extraDeprecated) {
		$displayed = [];

		foreach ($allFiles as $xmlfile) {
			$template = readXmlFile($xmlfile);
			if ( ! $template ) {
				continue;
			}
			if ( $template['Blacklist'] ?? false ) {
				continue;
			}

			$template['Overview'] = fixDescription($template['Overview']);
			$template['Description'] = $template['Overview'];
			$template['CardDescription'] = $template['Overview'];
			$template['InstallPath'] = $xmlfile;
			$template['UnknownCompatible'] = true;
			$template['Removable'] = true;
			$template['ID'] = false; // Replaced below when the app is still in the feed

			$isRunning = false;
			foreach ($info as $installedDocker) {
				if ( ! startsWith(str_replace("library/","",$installedDocker['Image']), $template['Repository']) && ! startsWith($installedDocker['Image'],$template['Repository']) ) {
					continue;
				}

				if ( $installedDocker['Name'] == $template['Name'] ) {
					$isRunning = true;
					continue;
				}
			}

			if ( $isRunning ) {
				continue;
			}

			$userTemplate = $template;
			$search = self::findInFeed($template, $templates);
			if ( $search !== false ) {
				$template = $templates[$search];
				$template['Overview'] = $userTemplate['Overview'];
				$template['Description'] = $userTemplate['Overview'];
				$template['CardDescription'] = $userTemplate['Overview'];
				$template['Removable'] = true;
				$template['InstallPath'] = $userTemplate['InstallPath'];
				$template['Name'] = $userTemplate['Name'];
				$template['SortName'] = str_replace("-"," ",$template['Name']);
			}

			$template = self::setModerationFlags($template, $userTemplate, $templates, $extraBlacklist, $extraDeprecated);

			if ( ! ($template['Blacklist'] ?? false) ) {
				$displayed[] = $template;
			}
		}

		return $displayed;
	}

	/**
	 * Installed .plg entries from the feed plus nested language-pack rows for Action Centre.
	 *
	 * @param int $updateCount
	 * @return list<array<string, mixed>>
	 */
	private static function collectInstalledPluginApplications($templates, $isActionCentre, &$updateCount) {
		$displayed = [];

		foreach ($templates as $template) {
			if ( ! ($template['Plugin'] ?? null) ) {
				continue;
			}

			/* Derive $filename from PluginURL — checkInstalledPlugin() and the
			   /var/log/plugins/... checks below are keyed off the installed
			   plugin filename produced by the plugin system, which comes from
			   PluginURL. Repository can diverge for custom XML, leaving us
			   reading the wrong file. */
			$pluginUrl = $template['PluginURL'] ?? null;
			if ( ! $pluginUrl ) {
				continue;
			}
			$filename = basename($pluginUrl);
			if ( ! checkInstalledPlugin($template) ) {
				continue;
			}

			$template['InstallPath'] = "/var/log/plugins/$filename";
			$template['Uninstall'] = true;

			if ( $isActionCentre && ($template['PluginURL'] ?? "") && ($template['Name'] ?? "") !== "Community Applications" ) {
				if ( strtolower(trim(ca_plugin("pluginURL","/var/log/plugins/$filename"))) !== strtolower(trim($template['PluginURL'] ?? "")) ) {
					continue;
				}

				$template = caSetPluginUpdate($template, $filename);
				if ( $template['UpdateAvailable'] ) {
					$template['actionCentre'] = true;
					$updateCount++;
				}
			}

			if ( $isActionCentre && ! ($template['Blacklist'] ?? false) && ! ($template['Deprecated'] ?? false) && ($template['Compatible'] ?? false) && ! ($template['actionCentre'] ?? null) ) {
				continue;
			}

			if ( $isActionCentre ) {
				$template['actionCentre'] = true;
			}

			$displayed[] = $template;
		}

		$displayed = array_merge($displayed, self::collectInstalledLanguagePacks($templates, $isActionCentre, $updateCount));

		return $displayed;
	}

	/**
	 * Language packs detected from boot config lang-*.xml with optional update badges for Action Centre.
	 *
	 * @param int $updateCount
	 * @return list<array<string, mixed>>
	 */
	private static function collectInstalledLanguagePacks($templates, $isActionCentre, &$updateCount) {
		$displayed = [];
		/* Source the user's installed language *plugins* from the boot config
		   directory (lang-<code>.xml files) — not /usr/local/emhttp/languages/
		   which holds the runtime-extracted folders. languageCheck() and the
		   plugin-system both treat lang-<code>.xml as the source of truth. */
		$languagesDir = CA_PATHS['installedLanguages'] ?? null;

		if ( ! $languagesDir || ! is_dir($languagesDir) ) {
			return $displayed;
		}

		$entries = scandir($languagesDir) ?: [];

		foreach ($entries as $entry) {
			if ( preg_match('/^lang-(.+)\.xml$/', $entry, $matches) !== 1 ) {
				continue;
			}
			$language = $matches[1];
			if ( $language === "en_US" ) {
				continue;
			}
			$index = searchArray($templates,"LanguagePack",$language);
			if ( $index === false ) {
				continue;
			}

			$languageTemplate = $templates[$index];
			$languageTemplate['Uninstall'] = true;

			if ( $isActionCentre ) {
				$languageTemplate['actionCentre'] = true;
				if ( ! languageCheck($languageTemplate) ) {
					continue;
				}

				$languageTemplate['UpdateAvailable'] = true;
				$updateCount++;
			}

			$displayed[] = $languageTemplate;
		}

		return $displayed;
	}

	/**
	 * Tally the four Installed / Previous Apps submenu populations (docker
	 * containers + plugins, in each of installed and "legacy" buckets) in a
	 * single sweep so the sidebar can enable/disable the submenu items
	 * without rendering full result pages.
	 *
	 * Mirrors the same context previous_apps() builds — feed array, moderation
	 * overrides, docker info / update status — so the counts agree byte-for-byte
	 * with what each submenu would actually render.
	 *
	 * @return array{instDocker:int,instPlugins:int,prevDocker:int,prevPlugins:int}
	 */
	public static function installedAndPreviousCounts(): array {
		$file = &$GLOBALS['templates'];
		$extraBlacklist = readJsonFile(CA_PATHS['extraBlacklist']) ?: [];
		$extraDeprecated = readJsonFile(CA_PATHS['extraDeprecated']) ?: [];
		$dockerRunning = caIsDockerRunning();
		$info = $dockerRunning ? getAllInfo() : [];
		$dockerUpdateStatus = self::loadDockerUpdateStatus($dockerRunning);
		$throwaway = 0;

		return [
			'instDocker'  => count(self::collectDockerApplications($dockerRunning, "true", "", $info, $throwaway, $file, $extraBlacklist, $extraDeprecated, $dockerUpdateStatus)),
			'instPlugins' => count(self::collectPluginApplications("true", "", $file, $throwaway)),
			'prevDocker'  => count(self::collectDockerApplications($dockerRunning, "", "", $info, $throwaway, $file, $extraBlacklist, $extraDeprecated, $dockerUpdateStatus)),
			'prevPlugins' => count(self::collectPluginApplications("", "", $file, $throwaway))
		];
	}

	/**
	 * Plugins moved to plugins-error / plugins-removed still listed for reinstall/removal in Previous Apps.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function collectLegacyPluginApplications($templates) {
		$displayed = [];
		$alreadySeen = [];

		$sources = [
			"/boot/config/plugins-error/*.plg",
			"/boot/config/plugins-removed/*.plg"
		];

		$allPlugs = [];
		foreach ($sources as $pattern) {
			$results = glob($pattern) ?: [];
			$allPlugs = array_merge($allPlugs, $results);
		}

		foreach ($allPlugs as $oldplug) {
			foreach ($templates as $template) {
				/* Skip non-plugin templates and guard against missing PluginURL
				   so basename() doesn't throw a notice on custom/local XML.
				   Match on PluginURL (which is what the plugin system installs
				   from) — falling back to Repository keeps legacy templates
				   working when only the older field is populated. */
				if ( ! ($template['Plugin'] ?? false) ) {
					continue;
				}
				$pluginRef = trim($template['PluginURL'] ?? $template['Repository'] ?? "");
				if ( basename($oldplug) != basename($pluginRef) ) {
					continue;
				}

				if ( file_exists("/boot/config/plugins/".basename($oldplug)) ) {
					continue;
				}

				if ( ($template['Blacklist'] ?? false) || ( ($GLOBALS['caSettings']['hideIncompatible'] == "true") && ! ($template['Compatible'] ?? false) ) ) {
					continue;
				}

				$oldPlugURL = trim(ca_plugin("pluginURL",$oldplug));
				if ( ! $oldPlugURL ) {
					continue;
				}

				/* Use $pluginRef (which already falls back to Repository) for the
				   exact-match too — otherwise legacy templates that only set
				   Repository pass the basename prefilter above and then always
				   fail this comparison, never showing up in Previous Apps. */
				if ( strtolower($pluginRef) != strtolower(trim($oldPlugURL)) ) {
					continue;
				}

				$template['Removable'] = true;
				$template['InstallPath'] = $oldplug;
				/* Dedup key normalized the same way the comparison above is so case/
				   whitespace variants of the same URL aren't treated as distinct. */
				$oldPlugURLKey = strtolower(trim($oldPlugURL));
				if ( isset($alreadySeen[$oldPlugURLKey]) ) {
					continue;
				}

				$alreadySeen[$oldPlugURLKey] = true;
				$displayed[] = $template;
				break;
			}
		}

		return $displayed;
	}
}
?>