<?php
/* Resolve missing or URL-valued template licences from a GitHub repository. */

/** Return [owner, repository, ref] only for supported GitHub URL shapes. */
function caGithubLicenceRepository(string $source): ?array {
  $parts = parse_url(trim($source));
  if (!is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)) return null;
  if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) return null;
  $host = strtolower((string)($parts['host'] ?? ''));
  if (!in_array($host, ['github.com', 'www.github.com', 'raw.githubusercontent.com', 'raw.github.com'], true)) return null;
  $segments = explode('/', trim((string)($parts['path'] ?? ''), '/'));
  if (count($segments) < 2) return null;
  $owner = $segments[0];
  $repo = preg_replace('/\.git$/i', '', $segments[1]);
  if (!preg_match('/^[A-Za-z0-9-]{1,39}$/', $owner) || !preg_match('/^[A-Za-z0-9._-]{1,100}$/', $repo)) return null;
  $ref = '';
  if (in_array($host, ['raw.githubusercontent.com', 'raw.github.com'], true)) {
    $ref = $segments[2] ?? '';
  } elseif (in_array($segments[2] ?? '', ['raw', 'blob', 'tree'], true)) {
    $ref = $segments[3] ?? '';
  }
  if ($ref !== '' && !preg_match('/^[A-Za-z0-9._-]{1,100}$/', $ref)) return null;
  return [$owner, $repo, $ref];
}

/** Fetch one small GitHub API response, without redirects to another host. */
function caFetchGithubLicenceMetadata(string $url) {
  if (!function_exists('curl_init')) return false;
  $body = '';
  $handle = curl_init($url);
  curl_setopt_array($handle, [
    CURLOPT_RETURNTRANSFER => false,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 3,
    CURLOPT_TIMEOUT => 6,
    CURLOPT_USERAGENT => 'CommunityApplications',
    CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json'],
    CURLOPT_WRITEFUNCTION => static function ($handle, $chunk) use (&$body) {
      if (strlen($body) + strlen($chunk) > 1048576) return 0;
      $body .= $chunk;
      return strlen($chunk);
    },
  ]);
  $ok = curl_exec($handle);
  $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
  curl_close($handle);
  return $ok !== false && $status === 200 ? $body : false;
}

/** Extract a declared SPDX identifier, then use GitHub's detected identifier. */
function caGithubLicenceLabel(string $response): string {
  $data = json_decode($response, true);
  if (!is_array($data) || ($data['type'] ?? '') !== 'file' || strpos((string)($data['path'] ?? ''), '/') !== false) return '';
  $content = ($data['encoding'] ?? '') === 'base64' ? base64_decode((string)($data['content'] ?? ''), true) : false;
  if (is_string($content) && preg_match('/SPDX-License-Identifier:\s*([A-Za-z0-9.+-]{1,64})/i', $content, $match)) {
    return $match[1];
  }
  $id = (string)($data['license']['spdx_id'] ?? '');
  return $id !== 'NOASSERTION' && preg_match('/^[A-Za-z0-9.+-]{1,64}$/', $id) ? $id : '';
}

/** Preserve explicit text; look up missing or URL-valued licences on GitHub. */
function caResolveLicence(string $declared, string $project, string $pluginUrl, string $cacheDir, ?callable $fetch = null): string {
  $declared = trim($declared);
  if ($declared !== '' && !filter_var($declared, FILTER_VALIDATE_URL)) return $declared;
  $repo = caGithubLicenceRepository($declared) ?? caGithubLicenceRepository($pluginUrl) ?? caGithubLicenceRepository($project);
  if ($repo === null) return '';
  [$owner, $name, $ref] = $repo;
  $url = 'https://api.github.com/repos/'.rawurlencode($owner).'/'.rawurlencode($name).'/license';
  if ($ref !== '') $url .= '?ref='.rawurlencode($ref);
  $cacheFile = rtrim($cacheDir, '/').'/github-licence-'.hash('sha256', $url).'.json';
  if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0777, true) && !is_dir($cacheDir)) return '';
  $lock = @fopen($cacheFile.'.lock', 'c');
  if ($lock === false) return '';
  try {
    if (!flock($lock, LOCK_EX)) return '';
    $cached = @json_decode((string)@file_get_contents($cacheFile), true);
    if (is_array($cached) && isset($cached['time'], $cached['label']) && time() - (int)$cached['time'] < 3600) {
      return (string)$cached['label'];
    }
    $response = $fetch ? $fetch($url) : caFetchGithubLicenceMetadata($url);
    $label = is_string($response) ? caGithubLicenceLabel($response) : '';
    @file_put_contents($cacheFile, json_encode(['time' => time(), 'label' => $label]), LOCK_EX);
    return $label;
  } finally {
    flock($lock, LOCK_UN);
    fclose($lock);
  }
}
