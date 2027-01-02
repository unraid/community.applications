<?php

class PinnedAppsHelpers {
	/**
	 * Unlink the cache files identified by the given CA_PATHS keys.
	 *
	 * Iterates the supplied keys and removes the on-disk file for each path that
	 * is present in CA_PATHS. Side effect: deletes files via @unlink().
	 *
	 * @param  array<int,string>|string  $cacheKeys  CA_PATHS keys whose files should be removed.
	 * @return void
	 */
	public static function clearPinnedCacheFiles($cacheKeys) {
		foreach ((array)$cacheKeys as $key) {
			if (!empty(CA_PATHS[$key])) {
				@unlink(CA_PATHS[$key]);
			}
		}
	}

	/**
	 * Locate the template entry matching a pinned "repository&sortName" identifier.
	 *
	 * Resolves a pinned app id into its concrete template, skipping blacklisted
	 * duplicates, mismatched SortName entries, and (when requested) incompatible
	 * apps. Compares by caPinKey, so `library/`, `_/` and `:latest` do not matter.
	 *
	 * @param  array<int,array<string,mixed>>  $templates         Template feed (passed by reference for memory).
	 * @param  string                          $pinned            "Repository&SortName" identifier.
	 * @param  bool                            $hideIncompatible  When true, skip templates that aren't compatible.
	 * @return array<string,mixed>|null Matching template, or null when nothing matches.
	 */
	public static function findPinnedTemplate(&$templates, $pinned, $hideIncompatible, $hideDeprecated = false) {
		[$repository, $sortName] = explode("&", $pinned, 2) + [1 => null];
		if ($sortName === null) {
			return null;
		}

		$key = caPinKey($repository, $sortName);
		$found = null;
		$image = fn($name) => preg_replace('~^(library|_)/~', '', (string)$name);
		foreach ($templates as $template) {
			if (($template['SortName'] ?? null) !== $sortName || caPinKey($template['Repository'] ?? "", $sortName) !== $key) continue;
			if (!empty($template['Blacklist'])) continue; #This handles things like duplicated templates
			if ($hideIncompatible && empty($template['Compatible'])) continue;
			if ($hideDeprecated && !empty($template['Deprecated'])) continue;

			/* Two apps can differ only by :latest. Then the one that was pinned wins. */
			if ($image($template['Repository']) === $image($repository)) return $template;
			$found = $found ?? $template;
		}

		return $found;
	}
}
