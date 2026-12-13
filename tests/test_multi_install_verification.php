<?php
// Run with: php tests/test_multi_install_verification.php
namespace MultiInstallTest;
$source = file_get_contents(__DIR__.'/../source/community.applications/usr/local/emhttp/plugins/community.applications/include/exec.php');
if (!preg_match('/^function verifyMultiInstall\(.*?^\}/ms', $source, $match)) throw new \RuntimeException('Missing handler');
eval('namespace MultiInstallTest; '.$match[0]);
function glob($pattern) { return ['/var/log/plugins/installed.plg']; }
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
check(['docker'=>['running','stopped','missing','missing'], 'plugin'=>['https://example.test/installed.plg?version=2','https://example.test/missing.plg']], ['missing'=>['missing','missing.plg']]);
check(['docker'=>['running','stopped'], 'plugin'=>['https://example.test/installed.plg']], ['missing'=>[]]);
$calls = $DockerClient->calls;
check(['docker'=>[], 'plugin'=>['https://example.test/missing.plg']], ['missing'=>['missing.plg']]);
if ($DockerClient->calls !== $calls) throw new \RuntimeException('Plugin-only batch queried Docker');
check(['docker'=>[[]], 'plugin'=>[]], ['error'=>'Invalid application name']);
check(['docker'=>'running', 'plugin'=>[]], ['error'=>'Invalid application list']);
$_POST['apps'] = [];
verifyMultiInstall();
if ($GLOBALS['result'] !== ['error'=>'Invalid application list']) throw new \RuntimeException('Invalid request accepted');
echo "PASS: fresh container inventory, stopped containers, plugin markers, duplicates, invalid input\n";
