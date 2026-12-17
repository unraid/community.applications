<?php
require_once __DIR__.'/../source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin_helpers.php';

function checkLicence($condition, $message) {
  if (!$condition) throw new RuntimeException($message);
}

$dir = sys_get_temp_dir().'/ca-licence-test-'.bin2hex(random_bytes(6));
mkdir($dir);
try {
  checkLicence(caGithubLicenceRepository('https://github.com/example/project/tree/main') === ['example', 'project', 'main'], 'project URL');
  checkLicence(caGithubLicenceRepository('https://raw.githubusercontent.com/example/project/beta/plugins/foo.plg') === ['example', 'project', 'beta'], 'plugin URL');
  foreach (['heads', 'tags'] as $kind) {
    checkLicence(caGithubLicenceRepository("https://raw.githubusercontent.com/example/project/refs/$kind/main/foo.plg") === ['example', 'project', 'main'], "full $kind ref in raw URL");
  }
  checkLicence(caGithubLicenceRepository('https://github.com/example/project/raw/refs/heads/main/foo.plg') === ['example', 'project', 'main'], 'full ref in GitHub URL');
  checkLicence(caGithubLicenceRepository('https://github.com.evil.test/example/project') === null, 'lookalike host');
  checkLicence(caGithubLicenceRepository('https://user@github.com/example/project') === null, 'URL credentials');

  $calls = 0;
  $fetch = function ($url) use (&$calls) {
    ++$calls;
    checkLicence($url === 'https://api.github.com/repos/example/project/license?ref=beta', 'fixed API URL and branch');
    return json_encode([
      'type' => 'file', 'path' => 'LICENSE', 'encoding' => 'base64',
      'content' => base64_encode("SPDX-License-Identifier: GPL-2.0-or-later\n"),
      'license' => ['spdx_id' => 'GPL-2.0'],
    ]);
  };
  $plugin = 'https://raw.githubusercontent.com/example/project/beta/plugins/foo.plg';
  checkLicence(caResolveLicence('', '', $plugin, $dir, $fetch) === 'GPL-2.0-or-later', 'missing plugin licence');
  checkLicence(caResolveLicence('https://example.com/badge.png', '', $plugin, $dir, $fetch) === 'GPL-2.0-or-later', 'URL-valued licence');
  checkLicence(caResolveLicence('https://github.com/example/project/blob/beta/LICENSE', '', '', $dir, $fetch) === 'GPL-2.0-or-later', 'GitHub licence URL without project or plugin URL');
  checkLicence($calls === 1, 'lookup cache');
  checkLicence(caResolveLicence('MIT', '', $plugin, $dir, $fetch) === 'MIT', 'explicit text');
  checkLicence(caResolveLicence('', 'https://example.com/project', '', $dir, $fetch) === '', 'non-GitHub project');
  checkLicence($calls === 1, 'no unsupported network lookup');
  $projectCalls = 0;
  $projectFetch = function ($url) use (&$projectCalls) {
    ++$projectCalls;
    checkLicence($url === 'https://api.github.com/repos/example/another/license', 'project default branch URL');
    return json_encode(['type' => 'file', 'path' => 'LICENCE.md', 'license' => ['spdx_id' => 'MIT']]);
  };
  checkLicence(caResolveLicence('', 'https://github.com/example/another', '', $dir, $projectFetch) === 'MIT', 'missing project licence');
  checkLicence(caResolveLicence('', 'https://github.com/example/another', 'https://example.com/plugin.plg', $dir, $projectFetch) === 'MIT', 'non-GitHub plugin URL uses project licence');
  checkLicence($projectCalls === 1, 'project lookup');
  checkLicence(caGithubLicenceLabel(json_encode(['type' => 'file', 'path' => 'docs/LICENSE', 'license' => ['spdx_id' => 'MIT']])) === '', 'root only');
  checkLicence(caGithubLicenceLabel(json_encode(['type' => 'file', 'path' => 'LICENSE', 'license' => ['spdx_id' => 'NOASSERTION']])) === '', 'unknown licence');
  $raceDir = sys_get_temp_dir().'/ca-licence-race-'.bin2hex(random_bytes(6));
  mkdir($raceDir);
  try {
    $raceFetch = function ($url) use ($raceDir) {
      foreach (glob($raceDir.'/*') ?: [] as $file) unlink($file);
      rmdir($raceDir);
      mkdir($raceDir);
      $valid = static function ($url) {
        return json_encode(['type' => 'file', 'path' => 'LICENSE', 'license' => ['spdx_id' => 'MIT']]);
      };
      checkLicence(caResolveLicence('', 'https://github.com/example/race', '', $raceDir, $valid) === 'MIT', 'post-reset lookup');
      return false;
    };
    checkLicence(caResolveLicence('', 'https://github.com/example/race', '', $raceDir, $raceFetch) === '', 'pre-reset failed lookup');
    $unexpected = static function ($url) { throw new RuntimeException('cache was overwritten after reset'); };
    checkLicence(caResolveLicence('', 'https://github.com/example/race', '', $raceDir, $unexpected) === 'MIT', 'post-reset cache survives stale lookup');
  } finally {
    foreach (glob($raceDir.'/*') ?: [] as $file) unlink($file);
    rmdir($raceDir);
  }
  foreach (['GPL-2.0-or-later WITH Bison-exception-2.2', 'MIT AND Apache-2.0', 'MIT OR Apache-2.0'] as $expression) {
    $compound = json_encode(['type' => 'file', 'path' => 'LICENSE', 'encoding' => 'base64',
      'content' => base64_encode("SPDX-License-Identifier: $expression\n"), 'license' => ['spdx_id' => 'MIT']]);
    checkLicence(caGithubLicenceLabel($compound) === '', 'reject partial SPDX expression: '.$expression);
  }
} finally {
  foreach (glob($dir.'/*') ?: [] as $file) unlink($file);
  rmdir($dir);
}
echo "Licence lookup checks passed\n";
