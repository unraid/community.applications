#!/usr/bin/php
<?php
/* Copyright 2026, Lime Technology and Andrew Zawadzki
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

/**
 * Remove named containers and their images, retaining templates and appdata.
 * Usage: uninstallDocker.php name [name ...] [nchan]
 * A quoted, asterisk-separated list is also accepted, like update_container.
 * ca_openDocker('uninstallDocker.php app1 app2 nchan', title, '', callback);
 */
$docroot = $docroot ?? '/usr/local/emhttp';
$args = array_slice($argv, 1);
$nchan = end($args) === 'nchan';
if ($nchan) {
	array_pop($args);
	require_once "$docroot/webGui/include/publish.php";
}

function uninstallDockerWrite(string $message): void {
	global $nchan;
	if ($nchan) {
		static $initialized = false;
		// Docker's addLog handler requires an existing logLine element.
		if (!$initialized) {
			publish('docker', "<p class='logLine'></p>", 1, false);
			$initialized = true;
		}
		publish('docker', "addLog\0".htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 1, false);
	} else {
		echo $message."\n";
	}
}

// Complete the task sheet even when an error interrupts the batch.
register_shutdown_function(function () use ($nchan) {
	$error = error_get_last();
	if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
		uninstallDockerWrite('Error: '.$error['message']);
	}
	if ($nchan) {
		publish('docker', '_DONE_', 1, false);
	}
});

$names = array_values(array_unique(explode('*', implode('*', $args))));
if (!$args || array_filter($names, function ($name) {;
	return !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/D', $name);
})) {
	uninstallDockerWrite('Usage: uninstallDocker.php name [name ...] [nchan]');
	exit(1);
}

$status = 0;
try {
	require_once "$docroot/plugins/dynamix.docker.manager/include/DockerClient.php";
	$client = new DockerClient();
	$containers = [];
	foreach ($client->getDockerContainers() as $container) {
		$containers[$container['Name']] = $container;
	}
	$images = [];
	foreach ($names as $name) {
		if (!isset($containers[$name])) {
			uninstallDockerWrite("Error: Container $name is not installed.");
			$status = 1;
			continue;
		}
		$container = $containers[$name];
		if ($container['Running']) {
			uninstallDockerWrite("Stopping container: $name");
			$result = $client->stopContainer($container['Id']);
			if ($result !== true) {
				uninstallDockerWrite("Error stopping $name: ".$result);
				$status = 1;
				continue;
			}
		}
		uninstallDockerWrite("Removing container: $name");
		$result = $client->removeContainer($name, $container['Id']);
		if ($result !== true) {
			uninstallDockerWrite("Error removing $name: ".$result);
			$status = 1;
			continue;
		}
		uninstallDockerWrite("Successfully removed container: $name");
		$images[$container['ImageId']] = true;
		// Invalidate immediately so partial success also refreshes CA's state.
		@unlink('/tmp/community.applications/tempFiles/info.json');
	}
	// Remove each shared image once, after all requested containers are removed.
	$remaining = $client->getDockerContainers();
	foreach (array_keys($images) as $image) {
		if (array_filter($remaining, function ($container) use ($image) {
			return $container['ImageId'] === $image;
		})) {
			uninstallDockerWrite("Keeping image $image: still used by another container.");
			continue;
		}
		uninstallDockerWrite("Removing image: $image");
		$result = $client->removeImage($image);
		if ($result !== true) {
			uninstallDockerWrite("Error removing image $image: ".$result);
			$status = 1;
		} else {
			uninstallDockerWrite("Successfully removed image: $image");
		}
	}
} catch (Throwable $error) {
	uninstallDockerWrite('Error: '.$error->getMessage());
	$status = 1;
}
uninstallDockerWrite($status ? 'Uninstall finished with errors.' : 'Uninstall complete.');
exit($status);
