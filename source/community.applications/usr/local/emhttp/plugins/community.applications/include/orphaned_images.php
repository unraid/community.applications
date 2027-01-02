<?php
/* Copyright 2026, Lime Technology and Andrew Zawadzki
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

/**
 * Docker images that no container uses, for the list in the Action Centre.
 *
 * An image is only listed when Docker gave a complete answer. A failed container
 * list looks the same as having no containers, and would make every image an orphan.
 */
class OrphanedImages {
	/**
	 * GET a list from the Docker API.
	 *
	 * @param string $url
	 * @return array<int,mixed>|null null when Docker did not answer with a list
	 */
	private static function dockerList(string $url): ?array {
		global $DockerClient;

		$isList = false;
		$code = null;
		$list = $DockerClient->getDockerJSON($url, 'GET', $code, function ($line) use (&$isList) {
			$isList = $isList || is_array(json_decode($line, true));
		});

		return $code === true && $isList ? $list : null;
	}

	/**
	 * Every image that no container uses, running or not, largest first.
	 *
	 * @return array<string,array{Id:string,Tags:list<string>,References:list<string>,Repository:string,Size:int,Created:int}> by image ID
	 */
	public static function find(): array {
		if ( ! caIsDockerRunning() ) {
			return [];
		}

		/* Images first: a container created between the two calls then counts as using its image. */
		$images = self::dockerList("/images/json?all=0");
		$containers = $images ? self::dockerList("/containers/json?all=1") : null;
		if ( $containers === null ) {
			return [];
		}

		$used = [];
		foreach ($containers as $container) {
			if ( empty($container['ImageID']) ) {
				return []; // Unknown image, so nothing can be called unused
			}
			$used[$container['ImageID']] = true;
			$used[DockerUtil::ensureImageTag($container['Image'] ?? "")] = true;
		}

		$orphans = [];
		foreach ($images as $image) {
			$id = $image['Id'] ?? "";
			if ( ! preg_match('/^sha256:[a-f0-9]{64}$/D', $id) || isset($used[$id]) ) {
				continue;
			}
			$isNamed = function ($name) { return strpos($name, "<none>") === false; };
			$tags = array_values(array_filter($image['RepoTags'] ?? [], $isNamed));
			foreach ($tags as $tag) {
				if ( isset($used[DockerUtil::ensureImageTag($tag)]) ) {
					continue 2;
				}
			}
			$digests = array_values(array_filter($image['RepoDigests'] ?? [], $isNamed));
			/* Removing the last tag of a repository also removes its digests. */
			$tagged = array_map(function ($tag) { return substr($tag, 0, (int)strrpos($tag, ":")); }, $tags);
			$untagged = array_filter($digests, function ($digest) use ($tagged) { return ! in_array(explode("@", $digest)[0], $tagged, true); });
			$orphans[$id] = [
				'Id' => $id,
				'Tags' => $tags,
				'References' => array_merge($tags, array_values($untagged)),
				'Repository' => explode("@", $digests[0] ?? "")[0], // The only name of an image without a tag
				'Size' => (int)($image['Size'] ?? 0),
				'Created' => (int)($image['Created'] ?? 0),
			];
		}
		uasort($orphans, function ($a, $b) { return $b['Size'] <=> $a['Size']; });

		return $orphans;
	}

	/**
	 * What the Keep list remembers for an image: its tags, so that a newer version stays kept, or its ID without any.
	 *
	 * @param array{Id:string,Tags:list<string>} $image
	 * @return list<string>
	 */
	private static function keepKeys(array $image): array {
		return $image['Tags'] ?: [$image['Id']];
	}

	/** @return list<string> */
	private static function readKept(): array {
		$kept = readJsonFile(CA_PATHS['keptImages']);
		return is_array($kept) ? array_values($kept) : [];
	}

	/**
	 * Save the Keep list. An empty one has no file, so the settings only offer to clear it when there is one.
	 *
	 * @param list<string> $kept
	 */
	private static function writeKept(array $kept): void {
		if ( $kept ) {
			writeJsonFile(CA_PATHS['keptImages'], $kept);
		} else {
			@unlink(CA_PATHS['keptImages']);
		}
	}

	/**
	 * Split the orphaned images into the ones to list and the ones the user keeps.
	 *
	 * @return array{0:array<string,array<string,mixed>>,1:array<string,array<string,mixed>>} listed, kept
	 */
	public static function split(): array {
		$orphans = self::find();
		$keptKeys = $orphans ? self::readKept() : [];
		$kept = array_filter($orphans, function ($image) use ($keptKeys) {
			return (bool)array_intersect(self::keepKeys($image), $keptKeys);
		});

		return [array_diff_key($orphans, $kept), $kept];
	}

	/** Whether there is an orphaned image that the user has not chosen to keep. */
	public static function needAction(): bool {
		return (bool)self::split()[0];
	}

	/** Hide an orphaned image from the Action Centre. */
	public static function keep(string $id): void {
		$image = self::find()[$id] ?? null;
		if ( $image ) {
			self::writeKept(array_values(array_unique(array_merge(self::readKept(), self::keepKeys($image)))));
		}
	}

	/** List the kept images again. A kept image that a container uses at the moment stays kept. */
	public static function showKept(): void {
		$keys = array_merge([], ...array_map([self::class, "keepKeys"], array_values(self::split()[1])));
		self::writeKept(array_values(array_diff(self::readKept(), $keys)));
	}

	/** Forget every kept image, also the ones that are in use or gone. */
	public static function clearKept(): void {
		self::writeKept([]);
	}

	/**
	 * Remove an image, after checking again that it is unused.
	 *
	 * This does not use DockerClient::removeImage(). That forces the removal, and Docker then also
	 * deletes the image of a stopped container. Without force Docker refuses, so a container that is
	 * created after the check is safe too.
	 *
	 * @param string $id
	 * @return true|string true, or the reason it was not removed
	 */
	public static function remove(string $id) {
		global $DockerClient;

		$image = self::find()[$id] ?? null;
		if ( ! $image ) {
			return tr("It could not be confirmed that this image is unused");
		}

		/* Without force Docker refuses an ID that several repositories refer to. The image goes away with its last reference. */
		$result = true;
		$removed = [];
		foreach (count($image['References']) > 1 ? $image['References'] : [$id] as $reference) {
			$code = null;
			$reply = $DockerClient->getDockerJSON("/images/$reference", 'DELETE', $code);
			if ( $code !== true ) {
				$result = (string)($reply['message'] ?? $code ?? tr("Docker did not respond"));
				break;
			}
			$removed = $reference === $id ? $image['Tags'] : array_merge($removed, [$reference]);
		}

		$updateStatus = DockerUtil::loadJSON(CA_PATHS['dockerUpdateStatus']);
		$remaining = array_diff_key($updateStatus, array_flip(array_map("DockerUtil::ensureImageTag", $removed)));
		if ( count($remaining) !== count($updateStatus) ) {
			DockerUtil::saveJSON(CA_PATHS['dockerUpdateStatus'], $remaining);
		}

		return $result;
	}

	/** Size in the same units as the docker command. */
	private static function formatSize(int $bytes): string {
		return $bytes >= 1e9 ? sprintf("%.1f GB", $bytes / 1e9) : max(1, (int)round($bytes / 1e6))." MB";
	}

	/**
	 * Saved templates by image, both with and without the tag.
	 *
	 * @return array<string,array{Name:string,Icon:string}>
	 */
	private static function savedApps(): array {
		$apps = [];
		foreach (glob(CA_PATHS['dockerManTemplates']."/*.xml") ?: [] as $file) {
			$template = readXmlFile($file, true, false);
			if ( ! $template || ! is_string($template['Repository'] ?? null) || ! is_string($template['Name'] ?? null) ) {
				continue;
			}
			$image = DockerUtil::parseImageTag($template['Repository']);
			$app = ['Name' => $template['Name'], 'Icon' => is_string($template['Icon'] ?? null) ? $template['Icon'] : ""];
			$apps["{$image['strRepo']}:{$image['strTag']}"] = $app;
			$apps[$image['strRepo']] = $apps[$image['strRepo']] ?? $app;
		}
		return $apps;
	}

	/**
	 * @param array<string,mixed> $image
	 * @param array<string,array{Name:string,Icon:string}> $apps
	 * @param array<int,array<string,mixed>> $containers
	 */
	private static function renderRow(array $image, array $apps, array $containers): string {
		global $DockerClient;

		$shortId = substr($image['Id'], 7, 12);
		$name = implode(", ", $image['Tags']) ?: ($image['Repository'] ?: $shortId);
		$parsed = DockerUtil::parseImageTag($image['Tags'][0] ?? $image['Repository']);
		$app = $apps["{$parsed['strRepo']}:{$parsed['strTag']}"] ?? $apps[$parsed['strRepo']] ?? null;

		$notes = [];
		if ( $app ) {
			$installed = caContainerByName($containers, $app['Name']) !== null;
			$notes[] = sprintf($installed ? tr("Left over from %s") : tr("From a previous app: %s"), $app['Name']);
		} else {
			$notes[] = tr("Not used by any container");
		}
		if ( ! $image['Tags'] ) {
			$notes[] = sprintf(tr("No tag, image ID %s"), $shortId);
		}

		$escape = function ($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8', false); };
		$icon = $app && caIsPublicHttpUrl($app['Icon']) ? $app['Icon'] : "/webGui/images/disk.png";
		$size = self::formatSize($image['Size']);
		/* Reproducible builds have no creation date, which would read as 56 years ago. */
		$created = $image['Created'] > 86400 ? tr((string)$DockerClient->humanTiming($image['Created']), 2) : "";

		return "<div class='caOrphan' data-image='{$image['Id']}' data-name='{$escape($name)}' data-size='{$image['Size']}'>"
			."<label class='ca_checkboxArea'><input type='checkbox' class='caOrphanSelect' aria-label='{$escape($name)}'></label>"
			."<img class='caOrphanIcon' src='{$escape($icon)}' alt='' referrerpolicy='no-referrer'>"
			."<div class='caOrphanText'><div class='caOrphanName' title='{$escape($name)}'>{$escape($name)}</div>"
			."<div class='caOrphanNote'>{$escape(implode(" - ", $notes))}</div></div>"
			."<div class='caOrphanSize'>{$size}</div>"
			."<div class='caOrphanCreated'>{$escape($created)}</div>"
			."<div class='caOrphanButtons'><div class='caButton caOrphanKeep' title='".tr("Hide this image from the Action Centre")."'>".tr("Keep")."</div>"
			."<div class='caButton caOrphanRemove'>".tr("Remove")."</div></div>"
			."</div>";
	}

	/**
	 * The list for the Action Centre.
	 *
	 * @return array{html:string,count:int,kept:int,hasKeepList:bool} kept counts the hidden images; the Keep list can have others
	 */
	public static function display(): array {
		[$listed, $kept] = self::split();
		$hasKeepList = (bool)self::readKept();
		if ( ! $listed && ! $kept ) {
			return ['html' => "", 'count' => 0, 'kept' => 0, 'hasKeepList' => $hasKeepList];
		}

		$summary = tr("There is nothing to clean up");
		if ( $listed ) {
			$size = self::formatSize((int)array_sum(array_column($listed, 'Size')));
			$summary = count($listed) === 1
				? sprintf(tr("1 image, up to %s can be freed"), $size)
				: sprintf(tr("%1\$s images, up to %2\$s can be freed"), count($listed), $size);
		}

		$html = "<div class='caOrphansHeader'><div><div class='caOrphansTitle'>".tr("Orphaned Images")."</div><div class='caOrphanNote'>$summary</div></div>";
		if ( $listed ) {
			$html .= "<div class='caOrphanButtons'><div class='caButton caOrphansAll'>".tr("Select all")."</div>"
				."<div class='caButton caOrphansRemove caMenuDisabled'>".tr("Remove selected")."</div></div>";
		}
		$html .= "</div>";

		$apps = $listed ? self::savedApps() : [];
		$containers = $apps ? getAllInfo() : [];
		foreach ($listed as $image) {
			$html .= self::renderRow($image, $apps, $containers);
		}
		if ( $kept ) {
			$html .= "<div class='caOrphansKept caOrphanNote'>".sprintf(tr("Kept and hidden: %s"), count($kept))
				."<div class='caButton caOrphansShowKept'>".tr("Show again")."</div></div>";
		}

		return ['html' => $html, 'count' => count($listed), 'kept' => count($kept), 'hasKeepList' => $hasKeepList];
	}
}
