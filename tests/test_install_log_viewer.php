<?php
$root = dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications';
$dir = sys_get_temp_dir().'/ca-log-viewer-'.bin2hex(random_bytes(6));
$pathsDir = $dir.'/plugins/community.applications/include';
mkdir($pathsDir, 0700, true);
$logPath = $dir.'/installLog.txt';
file_put_contents($pathsDir.'/paths.php', '<?php define("CA_PATHS", ["installLog" => '.var_export($logPath, true).']);');
$html = '<span class="success">Installed &amp; ready</span><br><b>Complete</b>';
file_put_contents($logPath, "<hr>\n$html\n");
try {
    $docroot = $dir;
    ob_start();
    include $root.'/scripts/showInstallLog';
    $output = ob_get_clean();
    if (!str_contains($output, $html)) throw new RuntimeException('Viewer must preserve dialog HTML');
    if (!str_contains($output, '<hr style="display:block">')) throw new RuntimeException('Entry separator must remain visible');
    echo "PASS: viewer preserves saved HTML formatting and visible entry separators\n";
} finally {
    unlink($logPath);
    unlink($pathsDir.'/paths.php');
    rmdir($pathsDir);
    rmdir(dirname($pathsDir));
    rmdir($dir.'/plugins');
    rmdir($dir);
}
