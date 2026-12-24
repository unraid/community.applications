<?php
namespace DockerUninstallCacheTest;
use DOMDocument;

// Run the production functions with fake Docker clients and a real temporary cache.
$root = dirname(__DIR__) . '/source/community.applications/usr/local/emhttp/plugins/community.applications/include/';
function loadFunction($file, $name, $nextMarker) {
    $source = file_get_contents($file);
    $start = strpos($source, 'function ' . $name . '(');
    $end = strpos($source, $nextMarker, $start);
    if ($start === false || $end === false) throw new \RuntimeException('Function not found');
    eval('namespace ' . __NAMESPACE__ . '; use \\DOMDocument; ' . substr($source, $start, $end - $start));
}
function getPost($key, $fallback) { return $GLOBALS['application']; }
function searchArray($rows, $key, $value) { foreach ($rows as $i => $row) if ($row[$key] === $value) return $i; return false; }
function exec($command) {} // Never run Docker commands in this test.
function debug($message) {}
function readJsonFile($file) { return is_file($file) ? json_decode(file_get_contents($file), true) : []; }
function writeJsonFile($file, $value) { file_put_contents($file, json_encode($value)); }
function postReturn($result) {
    if ($result['status'] !== 'Uninstalled') throw new \RuntimeException('Unexpected uninstall response');
    if (getAllInfo() !== $GLOBALS['expected']) throw new \RuntimeException('Removed container remains in installed cache after uninstall');
}
loadFunction($root . 'exec.php', 'uninstall_docker', 'function pinApp(');
loadFunction($root . 'helpers.php', 'getAllInfo', 'function debug(');
$cache = tempnam(sys_get_temp_dir(), 'ca-cache-');
$application = tempnam(sys_get_temp_dir(), 'ca-template-');
$caPaths = ['info' => $cache];
$caSettings = ['dockerRunning' => true];
$DockerTemplates = new class { function getAllInfo(...$args) { return []; } };
$DockerClient = new class {
    public $containers;
    function getDockerContainers() { return $this->containers; }
    function removeContainer($name, $id) { $this->containers = array_values(array_filter($this->containers, fn($c) => $c['Name'] !== $name)); }
    function removeImage($id) {}
};
try {
    file_put_contents($application, '<Container><Name>removed</Name></Container>');
    foreach ([false, true] as $keepOther) {
        $DockerClient->containers = [['Name' => 'removed', 'Running' => false, 'Id' => 'one', 'ImageId' => 'image-one']];
        $other = ['Name' => 'kept', 'Running' => false, 'Id' => 'two', 'ImageId' => 'image-two', 'running' => null, 'url' => null, 'TSurl' => null, 'template' => null];
        if ($keepOther) $DockerClient->containers[] = $other;
        $expected = $keepOther ? [$other] : [];
        writeJsonFile($cache, $DockerClient->containers);
        uninstall_docker();
        if (getAllInfo() !== $expected) throw new \RuntimeException('Subsequent installed lookup is stale');
    }
    echo "Docker uninstall cache tests passed (last container and remaining container)\n";
} finally {
    @unlink($cache);
    @unlink($application);
}
