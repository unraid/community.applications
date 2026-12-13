<?php
namespace CAAuditDownloadPolicy;
// Verify the real download entry point delegates before transport; no network I/O.
$source = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/helpers.php');
preg_match('/^function download_url\(.*?^}/ms', $source, $match);
eval('namespace CAAuditDownloadPolicy;'.$match[0]);
define('CA_PATHS', ['pluginProxy'=>'https://proxy.example.test/']);
function debug($text) {}
function ca_publish($channel,$text) {}
function getenv($key) {return false;}
function is_file($path) {return false;}
function startsWith($text,$prefix) {return strpos($text,$prefix)===0;}
function curl_init() {return new \stdClass();}
function curl_setopt_array($ch,$options) {return true;}
function curl_exec($ch) {$GLOBALS['transport'][]='unchecked';return 'readme';}
function curl_errno($ch) {return 0;}
function curl_error($ch) {return '';}
function sleep($seconds) {return 0;}
function unlink($path) {return true;}
function caDownloadLandedOnPublicUrl($ch) {return true;}
function caCurlExecPublic(&$ch,$options,$url) {
 $GLOBALS['transport'][]='checked';
 $GLOBALS['checkedUrl']=$url;
 $GLOBALS['checkedUrls'][]=$url;
 if (isset($GLOBALS['responses'])) return array_shift($GLOBALS['responses']);
 return 'readme';
}
$GLOBALS['transport']=[];
$body=download_url('https://docs.example.test/readme', '', 10);
if ($body!=='readme' || $GLOBALS['transport']!==['checked'] || ($GLOBALS['checkedUrl']??'')!=='https://docs.example.test/readme') {
 fwrite(STDERR, 'FAIL: download_url must use the checked transport before any connection; observed '.json_encode($GLOBALS['transport'])."\n");exit(1);
}
echo "PASS: download_url uses destination-checked transport\n";

$original = 'https://docs.example.test/readme';
$proxied = CA_PATHS['pluginProxy'].$original;
foreach ([[false, 'readme'], [false, false]] as $responses) {
 $expected = $responses[1];
 $GLOBALS['responses']=$responses;
 $GLOBALS['checkedUrls']=[];
 $body=download_url($proxied, '', 10);
 if ($body !== $expected || $GLOBALS['checkedUrls'] !== [$proxied, $original]) {
  fwrite(STDERR, "FAIL: proxy failure without a cURL error must retry the original through checked transport\n");exit(1);
 }
}
echo "PASS: proxy preflight failures retry checked direct transport and preserve failure results\n";
