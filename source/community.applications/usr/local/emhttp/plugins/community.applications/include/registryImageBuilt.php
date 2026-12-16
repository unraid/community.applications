<?php

/** Read the build time of the linux/amd64 image addressed by a public registry tag. */
function caRegistryImageBuiltAt($repository) {
  if ( ! preg_match('#^([a-z0-9.-]+(?::[0-9]{2,5})?)/([a-zA-Z0-9._-]+(?:/[a-zA-Z0-9._-]+)*)(?::([a-zA-Z0-9_][a-zA-Z0-9_.-]{0,127}))?$#', $repository, $parts) )
    return null;
  $host = $parts[1];
  $image = $parts[2];
  $tag = $parts[3] ?? 'latest';
  foreach ( explode('/', $image) as $segment ) {
    if ( $segment === '.' || $segment === '..' ) return null;
  }

  $tokens = [];
  $accept = 'Accept: application/vnd.oci.image.index.v1+json, application/vnd.docker.distribution.manifest.list.v2+json, application/vnd.oci.image.manifest.v1+json, application/vnd.docker.distribution.manifest.v2+json';
  $manifest = caRegistryFetch("https://$host/v2/$image/manifests/".rawurlencode($tag), [$accept], $tokens);
  if ( ! $manifest ) return null;
  $base = caRegistryManifestBase($manifest['url']);
  if ( ! $base ) return null;
  $json = json_decode($manifest['body'], true);
  if ( ! is_array($json) || ($json['schemaVersion'] ?? null) !== 2 ) return null;

  if ( isset($json['manifests']) ) {
    if ( ! is_array($json['manifests']) ) return null;
    $digest = null;
    foreach ( $json['manifests'] as $entry ) {
      if ( ($entry['platform']['os'] ?? null) === 'linux' && ($entry['platform']['architecture'] ?? null) === 'amd64' ) {
        $digest = $entry['digest'] ?? null;
        break;
      }
    }
    if ( ! caRegistryValidDigest($digest) ) return null;
    $manifest = caRegistryFetch("$base/manifests/$digest", [$accept], $tokens);
    if ( ! $manifest || ! caRegistryManifestBase($manifest['url']) ) return null;
    if ( hash('sha256', $manifest['body']) !== substr($digest, 7) ) return null;
    $base = caRegistryManifestBase($manifest['url']);
    $json = json_decode($manifest['body'], true);
    if ( ! is_array($json) || ($json['schemaVersion'] ?? null) !== 2 ) return null;
  }

  $mediaType = $json['config']['mediaType'] ?? null;
  if ( ! in_array($mediaType, ['application/vnd.oci.image.config.v1+json', 'application/vnd.docker.container.image.v1+json'], true) ) return null;
  $digest = $json['config']['digest'] ?? null;
  if ( ! caRegistryValidDigest($digest) ) return null;
  $config = caRegistryFetch("$base/blobs/$digest", [], $tokens);
  if ( ! $config ) return null;
  if ( hash('sha256', $config['body']) !== substr($digest, 7) ) return null;
  $json = json_decode($config['body'], true);
  if ( ! is_array($json) ) return null;
  if ( ! array_key_exists('created', $json) || $json['created'] === null ) return null;
  return caRegistryCreatedTime($json['created']);
}

function caRegistryValidDigest($digest) {
  return is_string($digest) && preg_match('/^sha256:[a-f0-9]{64}$/', $digest);
}

function caRegistryManifestBase($url) {
  $parts = parse_url($url);
  if ( ! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || ! isset($parts['host'])
       || ! preg_match('#^/v2/([a-zA-Z0-9._-]+(?:/[a-zA-Z0-9._-]+)*)/manifests/[^/]+$#', $parts['path'] ?? '', $match) )
    return null;
  $port = isset($parts['port']) ? ':'.$parts['port'] : '';
  return "https://{$parts['host']}$port/v2/{$match[1]}";
}

/** The OCI config field is RFC 3339 text, not an epoch value. */
function caRegistryCreatedTime($created) {
  if ( ! is_string($created) || ! preg_match('/^(\d{4})-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/i', $created, $parts)
       || ! checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]) )
    return ['status' => 'invalid'];
  try {
    $time = (new DateTimeImmutable($created))->getTimestamp();
  } catch (Exception $e) {
    return ['status' => 'invalid'];
  }
  return ($time > 86400 && $time <= time() + 86400) ? ['status' => 'valid', 'time' => $time] : null;
}

/** GET with registry Bearer challenges and bounded, separately validated redirects. */
function caRegistryFetch($url, $headers, &$tokens) {
  $challenged = [];
  for ( $step = 0; $step < 8; $step++ ) {
    $scope = caRegistryScope($url);
    $host = parse_url($url, PHP_URL_HOST);
    $key = $host.'|'.$scope;
    $requestHeaders = $headers;
    if ( $scope && isset($tokens[$key]) ) $requestHeaders[] = 'Authorization: Bearer '.$tokens[$key];
    $response = caRegistryHttp($url, $requestHeaders);
    if ( ! $response ) return null;
    if ( $response['status'] === 200 ) return ['body' => $response['body'], 'url' => $url];
    if ( in_array($response['status'], [301, 302, 303, 307, 308], true) ) {
      $url = $response['redirect'];
      continue;
    }
    if ( $response['status'] !== 401 || ! $scope || isset($challenged[$key]) ) return null;
    $challenged[$key] = true;
    $challenge = caRegistryBearerChallenge($response['auth']);
    if ( ! $challenge ) return null;
    $query = ['scope' => $scope];
    if ( isset($challenge['service']) ) $query['service'] = $challenge['service'];
    $realm = $challenge['realm'];
    $tokenURL = $realm.(strpos($realm, '?') === false ? '?' : '&').http_build_query($query);
    $tokenResponse = caRegistryHttp($tokenURL, []);
    if ( ! $tokenResponse || $tokenResponse['status'] !== 200 ) return null;
    $tokenJson = json_decode($tokenResponse['body'], true);
    $token = $tokenJson['token'] ?? ($tokenJson['access_token'] ?? null);
    if ( ! is_string($token) || ! preg_match('/^[A-Za-z0-9._~+\/-]+={0,2}$/', $token) ) return null;
    $tokens[$key] = $token;
  }
  return null;
}

function caRegistryScope($url) {
  $path = parse_url($url, PHP_URL_PATH);
  if ( ! is_string($path) || ! preg_match('#^/v2/([a-zA-Z0-9._-]+(?:/[a-zA-Z0-9._-]+)*)/(?:manifests|blobs)/[^/]+$#', $path, $parts) )
    return null;
  return 'repository:'.$parts[1].':pull';
}

function caRegistryBearerChallenge($header) {
  if ( ! is_string($header) || ! preg_match('/^Bearer\s+/i', $header) ) return null;
  preg_match_all('/([a-z_]+)="([^"]*)"/i', $header, $matches, PREG_SET_ORDER);
  $fields = [];
  foreach ( $matches as $match ) $fields[strtolower($match[1])] = $match[2];
  if ( empty($fields['realm']) || ! caRegistryPublicTargets($fields['realm']) ) return null;
  if ( isset($fields['service']) && ! preg_match('/^[a-zA-Z0-9._:-]+$/', $fields['service']) ) return null;
  return $fields;
}

/** Resolve and pin public HTTPS destinations before connecting, including redirects. */
function caRegistryPublicTargets($url) {
  $parts = parse_url($url);
  if ( ! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])
       || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) ) return [];
  $host = $parts['host'];
  if ( ! preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/i', $host) || strpos($host, '.') === false ) return [];
  $addresses = @gethostbynamel($host) ?: [];
  foreach ( (@dns_get_record($host, DNS_AAAA) ?: []) as $record ) {
    if ( isset($record['ipv6']) ) $addresses[] = $record['ipv6'];
  }
  $targets = [];
  $port = $parts['port'] ?? 443;
  foreach ( array_unique($addresses) as $address ) {
    if ( ! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) ) continue;
    if ( strpos($address, ':') === false ) {
      $octets = array_map('intval', explode('.', $address));
      if ( $octets[0] >= 224 || ($octets[0] === 100 && $octets[1] >= 64 && $octets[1] <= 127)
           || ($octets[0] === 198 && in_array($octets[1], [18, 19], true)) ) continue;
    } else {
      $packed = inet_pton($address);
      if ( ($packed === false) || (ord($packed[0]) & 0xe0) !== 0x20
           || substr($packed, 0, 2) === "\x20\x02" || substr($packed, 0, 4) === "\x20\x01\x00\x00" ) continue;
      $address = '['.$address.']';
    }
    $targets[] = "$host:$port:$address:$port";
  }
  return $targets;
}

function caRegistryHttp($url, $headers) {
  $targets = caRegistryPublicTargets($url);
  if ( ! $targets ) return null;
  foreach ( $targets as $target ) {
    $body = '';
    $auth = null;
    $options = [
      CURLOPT_URL => $url,
      CURLOPT_CONNECT_TO => [$target],
      CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
      CURLOPT_RETURNTRANSFER => false,
      CURLOPT_FOLLOWLOCATION => false,
      CURLOPT_CONNECTTIMEOUT => 8,
      CURLOPT_TIMEOUT => 15,
      CURLOPT_HTTPHEADER => $headers,
      CURLOPT_HEADERFUNCTION => function($ch, $line) use (&$auth) {
        if ( strpos($line, 'HTTP/') === 0 ) $auth = null;
        if ( stripos($line, 'WWW-Authenticate:') === 0 ) {
          $challenge = trim(substr($line, 17));
          if ( preg_match('/^Bearer\s+/i', $challenge) ) $auth = $challenge;
        }
        return strlen($line);
      },
      CURLOPT_WRITEFUNCTION => function($ch, $chunk) use (&$body) {
        if ( strlen($body) + strlen($chunk) > 1048576 ) return 0;
        $body .= $chunk;
        return strlen($chunk);
      }
    ];
    if ( function_exists('caApplyProxyCfg') ) {
      caApplyProxyCfg($options);
    } elseif ( ! getenv('http_proxy') && is_file('/boot/config/plugins/community.applications/proxy.cfg') ) {
      $proxy = @parse_ini_file('/boot/config/plugins/community.applications/proxy.cfg');
      if ( $proxy ) {
        $options[CURLOPT_PROXY] = $proxy['proxy'];
        $options[CURLOPT_PROXYPORT] = intval($proxy['port']);
        $options[CURLOPT_HTTPPROXYTUNNEL] = intval($proxy['tunnel']);
      }
    }
    $ch = curl_init();
    curl_setopt_array($ch, $options);
    $ok = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $redirect = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    $error = curl_errno($ch);
    if ( PHP_MAJOR_VERSION < 8 ) curl_close($ch);
    if ( $ok ) return ['status' => $status, 'body' => $body, 'redirect' => $redirect, 'auth' => $auth];
    if ( ! in_array($error, [CURLE_COULDNT_CONNECT, CURLE_OPERATION_TIMEDOUT, CURLE_SSL_CONNECT_ERROR], true) ) return null;
  }
  return null;
}
