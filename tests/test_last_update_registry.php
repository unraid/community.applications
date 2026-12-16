<?php
require_once __DIR__ . '/lib.php';

// Load the production handler without booting Unraid's request dispatcher.
$root = dirname(__DIR__) . '/source/community.applications/usr/local/emhttp/plugins/community.applications/';
$source = file_get_contents($root . 'include/exec.php');
$start = strpos($source, 'function getLastUpdate($ID) {');
$end = strpos($source, "/**\n * Update the persisted", $start);
eval(substr($source, $start, $end - $start));

function searchArray($items, $key, $value) {
  foreach ($items as $index => $item) if ($item[$key] === $value) return $index;
  return false;
}
function caRegistryImageBuiltAt($repository) {
  $GLOBALS['registryRequest'] = $repository;
  return $GLOBALS['registryResult'];
}
function download_url($url) {
  $GLOBALS['hubRequest'] = $url;
  return json_encode(['last_updated' => '2024-10-18T21:30:55Z']);
}

$GLOBALS['templates'] = [['ID' => 'app', 'Repository' => 'ghcr.io/example/image:alpine']];
$GLOBALS['registryResult'] = ['status' => 'valid', 'time' => strtotime('2026-12-10T22:27:45Z')];
$GLOBALS['registryRequest'] = null;
$GLOBALS['hubRequest'] = null;
$result = getLastUpdate('app');
eq('specific GHCR tag build date', ['date' => 'Dec 10, 2026', 'label' => 'Image built:'], $result);
eq('specific tag was requested', 'ghcr.io/example/image:alpine', $GLOBALS['registryRequest']);
eq('GHCR does not query Docker Hub', null, $GLOBALS['hubRequest']);

$GLOBALS['registryResult'] = ['status' => 'invalid'];
eq('malformed created field', ['date' => 'Unknown Time Format', 'label' => 'Image built:'], getLastUpdate('app'));
$GLOBALS['registryResult'] = null;
eq('missing registry date keeps feed value', null, getLastUpdate('app'));

$GLOBALS['templates'][0]['Repository'] = 'quay.io/example/image:alpine';
$GLOBALS['registryResult'] = ['status' => 'valid', 'time' => strtotime('2026-12-10T22:27:45Z')];
$result = getLastUpdate('app');
eq('other registries use their own endpoint', 'Image built:', is_array($result) ? ($result['label'] ?? null) : null);
eq('other registry reference', 'quay.io/example/image:alpine', $GLOBALS['registryRequest']);

$GLOBALS['templates'][0]['Repository'] = 'example/image:alpine';
eq('Docker Hub specific tag date', 'Oct 18, 2024', getLastUpdate('app'));
eq('Docker Hub specific tag URL', 'https://registry.hub.docker.com/v2/repositories/example/image/tags/alpine', $GLOBALS['hubRequest']);

foreach (['latest', '24.04'] as $tag) {
  $GLOBALS['templates'][0]['Repository'] = 'ubuntu:'.$tag;
  $GLOBALS['registryRequest'] = null;
  $GLOBALS['hubRequest'] = null;
  eq('official Docker Hub '.$tag.' date', 'Oct 18, 2024', getLastUpdate('app'));
  eq('official Docker Hub '.$tag.' tag URL', 'https://registry.hub.docker.com/v2/repositories/library/ubuntu/tags/'.$tag, $GLOBALS['hubRequest']);
  eq('official Docker Hub '.$tag.' avoids OCI lookup', null, $GLOBALS['registryRequest']);
}

suite_done();
