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
function caDownloadLandedOnPublicUrl($ch) {return true;}
function caCurlExecPublic(&$ch,$options,$url) {
 $GLOBALS['transport'][]='checked';
 $GLOBALS['checkedUrl']=$url;
 return 'readme';
}
$GLOBALS['transport']=[];
$body=download_url('https://docs.example.test/readme', '', 10);
if ($body!=='readme' || $GLOBALS['transport']!==['checked'] || ($GLOBALS['checkedUrl']??'')!=='https://docs.example.test/readme') {
 fwrite(STDERR, 'FAIL: download_url must use the checked transport before any connection; observed '.json_encode($GLOBALS['transport'])."\n");exit(1);
}
echo "PASS: download_url uses destination-checked transport\n";
