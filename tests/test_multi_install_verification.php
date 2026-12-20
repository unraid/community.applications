<?php
// Run with: php tests/test_multi_install_verification.php
namespace MultiInstallTest;
require_once __DIR__.'/../source/community.applications/usr/local/emhttp/plugins/community.applications/include/plugin_identity.php';
$source = file_get_contents(__DIR__.'/../source/community.applications/usr/local/emhttp/plugins/community.applications/include/exec.php');
if (!preg_match('/^function verifyMultiInstall\(.*?^\}/ms', $source, $match)) throw new \RuntimeException('Missing handler');
eval('namespace MultiInstallTest; '.$match[0]);
function glob($pattern) { return ['/var/log/plugins/installed.plg', '/var/log/plugins/community.applications.plg']; }
function ca_plugin($field, $path) {
    return basename($path) === 'installed.plg' ? 'https://example.test/installed.plg'
        : 'https://raw.githubusercontent.com/unraid/community.applications/pr-previews/pr/127/community.applications.plg';
}
function caDropInfoCache() { $GLOBALS['cacheDrops'] = ($GLOBALS['cacheDrops'] ?? 0) + 1; }
function postReturn($result) { $GLOBALS['result'] = $result; }
$DockerClient = new class {
    public $calls = 0;
    public function getDockerContainers() {
        $this->calls++;
        return [['Name'=>'running', 'Running'=>true], ['Name'=>'stopped', 'Running'=>false]];
    }
};
function check($apps, $expected) {
    $_POST['apps'] = json_encode($apps);
    verifyMultiInstall();
    if ($GLOBALS['result'] !== $expected) throw new \RuntimeException(json_encode($GLOBALS['result']));
}
check(['docker'=>['running','stopped','missing','missing'], 'plugin'=>['https://example.test/installed.plg','https://example.test/missing.plg']], ['missing'=>['missing','missing.plg']]);
check(['docker'=>['running','stopped'], 'plugin'=>['https://example.test/installed.plg']], ['missing'=>[]]);
if ($cacheDrops !== 2) throw new \RuntimeException('Docker batches must drop the cached container list');
$calls = $DockerClient->calls;
check(['docker'=>[], 'plugin'=>['https://example.test/missing.plg']], ['missing'=>['missing.plg']]);
if ($DockerClient->calls !== $calls) throw new \RuntimeException('Plugin-only batch queried Docker');
if ($cacheDrops !== 2) throw new \RuntimeException('Plugin-only batch dropped the container cache');
check(['docker'=>[[]], 'plugin'=>[]], ['error'=>'Invalid application name']);
check(['docker'=>'running', 'plugin'=>[]], ['error'=>'Invalid application list']);
$_POST['apps'] = [];
verifyMultiInstall();
if ($GLOBALS['result'] !== ['error'=>'Invalid application list']) throw new \RuntimeException('Invalid request accepted');
echo "PASS: fresh container inventory, stopped containers, plugin markers, duplicates, invalid input\n";

check(['docker'=>[], 'plugin'=>['https://different-release.example/installed.plg']], ['missing'=>['installed.plg']]);
check(['docker'=>[], 'plugin'=>['https://raw.githubusercontent.com/unraid/community.applications/master/plugins/community.applications.plg']], ['missing'=>[]]);
check(['docker'=>[], 'plugin'=>['https://raw.githubusercontent.com/unraid/community.applications/next/plugins/community.applications.plg']], ['missing'=>['community.applications.plg']]);
echo "PASS: plugin release URL identity and canonical preview matching\n";
