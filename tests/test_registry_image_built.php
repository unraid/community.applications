<?php
require_once __DIR__ . '/lib.php';

// Keep the production parser and registry flow; replace only network I/O.
$root = dirname(__DIR__) . '/source/community.applications/usr/local/emhttp/plugins/community.applications/';
$source = file_get_contents($root . 'include/helpers.php');
$start = strpos($source, 'function caRegistryImageBuiltAt(');
$end = strpos($source, 'function caRegistryPublicTargets(', $start);
eval(substr($source, $start, $end - $start));

function caRegistryPublicTargets($url) {
  return strpos($url, 'https://') === 0 ? ['mock-public-target'] : [];
}
function caRegistryHttp($url, $headers) {
  $GLOBALS['requests'][] = [$url, $headers];
  $config = json_encode(['created' => $GLOBALS['created']]);
  $configDigest = 'sha256:' . hash('sha256', $config);
  $child = json_encode(['schemaVersion' => 2, 'config' => [
    'mediaType' => 'application/vnd.oci.image.config.v1+json',
    'digest' => $configDigest,
  ]]);
  $childDigest = 'sha256:' . hash('sha256', $child);
  $index = json_encode(['schemaVersion' => 2, 'manifests' => [
    ['platform' => ['os' => 'linux', 'architecture' => 'arm64'], 'digest' => 'sha256:' . str_repeat('a', 64)],
    ['platform' => ['os' => 'linux', 'architecture' => 'amd64'], 'digest' => $childDigest],
  ]]);
  $reply = static function($status, $body = '', $redirect = '', $auth = null) {
    return compact('status', 'body', 'redirect', 'auth');
  };
  if (strpos($url, 'https://registry.example.test') === 0) {
    $GLOBALS['portRequests'][] = [$url, $headers];
    if (strpos($url, '/token?') !== false) return $reply(200, '{"token":"port-token"}');
    if (strpos($url, 'https://registry.example.test:8443/') === 0) return $reply(200, '{}');
    if (!in_array('Authorization: Bearer port-token', $headers, true))
      return $reply(401, '', '', 'Bearer realm="https://registry.example.test/token",service="registry.example.test"');
    return $reply(302, '', 'https://registry.example.test:8443/v2/example/image/manifests/latest');
  }
  if (strpos($url, 'https://lscr.io/v2/') === 0)
    return $reply(302, '', str_replace('https://lscr.io/', 'https://ghcr.io/', $url));
  if (strpos($url, 'https://ghcr.io/token?') === 0)
    return $reply(200, '{"token":"test-token"}');
  if (strpos($url, 'https://ghcr.io/v2/') === 0 && !in_array('Authorization: Bearer test-token', $headers, true))
    return $reply(401, '', '', 'Bearer realm="https://ghcr.io/token",service="ghcr.io"');
  if (strpos($url, '/manifests/alpine') !== false) return $reply(200, $index);
  if (strpos($url, '/manifests/sha256:') !== false) return $reply(200, $child);
  if (strpos($url, '/blobs/sha256:') !== false)
    return $reply(302, '', 'https://pkg-containers.githubusercontent.com/config');
  if (strpos($url, 'https://pkg-containers.githubusercontent.com/') === 0)
    return $reply(200, $GLOBALS['tamper'] ? $config . ' ' : $config);
  return null;
}

$GLOBALS['created'] = '2026-12-10T22:27:45.686693431Z';
$GLOBALS['tamper'] = false;
$GLOBALS['requests'] = [];
$result = caRegistryImageBuiltAt('lscr.io/linuxserver/adguardhome-sync:alpine');
eq('LSCR redirect and tag build time', ['status' => 'valid', 'time' => strtotime($GLOBALS['created'])], $result);
ok('LSCR manifest requested first', strpos($GLOBALS['requests'][0][0], 'https://lscr.io/v2/linuxserver/adguardhome-sync/manifests/alpine') === 0);
ok('Bearer token requested for redirect target', count(array_filter($GLOBALS['requests'], static function($request) {
  return strpos($request[0], 'https://ghcr.io/token?') === 0;
})) === 1);

$GLOBALS['created'] = 'not-a-date';
eq('invalid created format', ['status' => 'invalid'], caRegistryImageBuiltAt('lscr.io/linuxserver/adguardhome-sync:alpine'));
$GLOBALS['created'] = null;
eq('missing created value', null, caRegistryImageBuiltAt('lscr.io/linuxserver/adguardhome-sync:alpine'));
$GLOBALS['created'] = '2026-12-10T22:27:45Z';
$GLOBALS['tamper'] = true;
eq('config digest mismatch', null, caRegistryImageBuiltAt('lscr.io/linuxserver/adguardhome-sync:alpine'));
eq('invalid calendar date', ['status' => 'invalid'], caRegistryCreatedTime('2026-02-31T22:27:45Z'));
eq('epoch number is not an ISO timestamp', ['status' => 'invalid'], caRegistryCreatedTime(1729287055));


$GLOBALS['portRequests'] = [];
$tokens = [];
caRegistryFetch('https://registry.example.test/v2/example/image/manifests/latest', [], $tokens);
$portRequest = end($GLOBALS['portRequests']);
ok('redirect to a different port does not receive the original token',
  strpos($portRequest[0], 'https://registry.example.test:8443/') === 0
  && !in_array('Authorization: Bearer port-token', $portRequest[1], true));

suite_done();
