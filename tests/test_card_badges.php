<?php
/* Focused regression coverage for the status labels shared by cards and the
   application sidebar. skin_helpers.php only defines functions at load time,
   so a minimal translation stub is sufficient for these pure badge tests. */

require_once __DIR__ . '/chatty.php';

function tr($text) {
	return $text;
}

require_once dirname(__DIR__) . "/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin_helpers.php";

function badgeAssertContains(string $needle, array $badges, string $message): void {
	CATest::must($message, strpos(implode("", $badges), $needle) !== false, "'$needle' is missing from " . implode("", $badges));
}

function badgeAssertNotContains(string $needle, array $badges, string $message): void {
	CATest::must($message, strpos(implode("", $badges), $needle) === false, "'$needle' is in " . implode("", $badges));
}

$update = caCollectBadges(['UpdateAvailable' => true]);
badgeAssertContains('UPDATE AVAILABLE', $update, 'pending updates use an action-oriented label');
badgeAssertNotContains('>UPDATED<', $update, 'pending updates are not described as already updated');

$unraidOfficial = caCollectBadges(['LTOfficial' => true, 'Official' => true]);
badgeAssertContains('UNRAID OFFICIAL', $unraidOfficial, 'Unraid-maintained apps identify the authority');
badgeAssertNotContains('DOCKER OFFICIAL', $unraidOfficial, 'Unraid official supersedes upstream official');

$dockerOfficial = caCollectBadges(['Official' => true]);
badgeAssertContains('DOCKER OFFICIAL', $dockerOfficial, 'upstream Docker images identify the authority');

$stopped = caCollectBadges(['Installed' => true, 'Running' => false]);
badgeAssertContains('stoppedCardBackground', $stopped, 'stopped containers have a distinct visual state');
badgeAssertContains('STOPPED', $stopped, 'stopped containers expose their runtime state');
badgeAssertNotContains('INSTALLED', $stopped, 'stopped replaces installed');

$running = caCollectBadges(['Installed' => true, 'Running' => true]);
badgeAssertContains('RUNNING', $running, 'running containers expose their runtime state');
badgeAssertNotContains('INSTALLED', $running, 'running replaces installed');

$noTemplate = caCollectBadges(['Running' => true]);
badgeAssertContains('RUNNING', $noTemplate, 'a matched container without a saved template still gets its badge');
$notInstalled = caCollectBadges(['Running' => null]);
badgeAssertNotContains('INSTALLED', $notInstalled, 'an app that is not installed gets no badge');

foreach ([['Plugin' => true], ['Language' => true], []] as $type) {
	$installed = caCollectBadges($type + ['Installed' => true, 'Running' => null]);
	badgeAssertContains('INSTALLED', $installed, 'apps without a container state read installed');
	badgeAssertNotContains('RUNNING', $installed, 'apps without a container state never read running');
}

echo "card badge assertions passed\n";
