<?php
// Run with: php tests/test_multi_install_verification.php
namespace MultiInstallTest;
require_once __DIR__.'/chatty.php';
require_once __DIR__.'/../source/community.applications/usr/local/emhttp/plugins/community.applications/include/plugin_identity.php';
$source = file_get_contents(__DIR__.'/../source/community.applications/usr/local/emhttp/plugins/community.applications/include/exec.php');
\CATest::must('verifyMultiInstall exists in exec.php', preg_match('/^function verifyMultiInstall\(.*?^\}/ms', $source, $match) === 1);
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
function check($label, $apps, $expected) {
    $_POST['apps'] = json_encode($apps);
    verifyMultiInstall();
    \CATest::mustEq($label, $expected, $GLOBALS['result']);
}
check('missing containers and plugins are listed once, stopped containers count as installed', ['docker'=>['running','stopped','missing','missing'], 'plugin'=>['https://example.test/installed.plg','https://example.test/missing.plg']], ['missing'=>['missing','missing.plg']]);
check('nothing is missing when everything is installed', ['docker'=>['running','stopped'], 'plugin'=>['https://example.test/installed.plg']], ['missing'=>[]]);
\CATest::mustEq('Docker batches must drop the cached container list', 2, $cacheDrops);
$calls = $DockerClient->calls;
check('a plugin-only batch finds the missing plugin', ['docker'=>[], 'plugin'=>['https://example.test/missing.plg']], ['missing'=>['missing.plg']]);
\CATest::mustEq('a plugin-only batch does not query Docker', $calls, $DockerClient->calls);
\CATest::mustEq('a plugin-only batch keeps the container cache', 2, $cacheDrops);
check('a container name that is not text is refused', ['docker'=>[[]], 'plugin'=>[]], ['error'=>'Invalid application name']);
check('a container list that is not a list is refused', ['docker'=>'running', 'plugin'=>[]], ['error'=>'Invalid application list']);
$_POST['apps'] = [];
verifyMultiInstall();
\CATest::mustEq('a request that is not JSON text is refused', ['error'=>'Invalid application list'], $GLOBALS['result']);
echo "PASS: fresh container inventory, stopped containers, plugin markers, duplicates, invalid input\n";

check('a plugin with the same file name from another URL is still missing', ['docker'=>[], 'plugin'=>['https://different-release.example/installed.plg']], ['missing'=>['installed.plg']]);
check('the installed CA preview counts as the stable CA', ['docker'=>[], 'plugin'=>['https://raw.githubusercontent.com/unraid/community.applications/master/plugins/community.applications.plg']], ['missing'=>[]]);
check('the installed CA preview does not count as CA next', ['docker'=>[], 'plugin'=>['https://raw.githubusercontent.com/unraid/community.applications/next/plugins/community.applications.plg']], ['missing'=>['community.applications.plg']]);
echo "PASS: plugin release URL identity and canonical preview matching\n";
