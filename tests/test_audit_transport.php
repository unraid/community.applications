<?php
namespace CAAuditTransport;
require_once __DIR__.'/chatty.php';
// Mock DNS and transport: these checks never connect to any destination.
$source = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/helpers.php');
foreach (['caShortIp','caPublicConnectTargets','caCurlExecPublic','caIsPrivateOrLoopbackHost'] as $name) {
 if (!preg_match('/^function '.$name.'\\(.*?^}/ms', $source, $match)) \CATest::must("$name exists in helpers.php", false, 'public destination transport is missing');
 eval('namespace CAAuditTransport;'.$match[0]);
}
function check($ok,$label) {\CATest::must($label, $ok);}
function caServerHostnames() {return [];}
function caIsPublicHttpUrl($url) {return in_array(parse_url($url, PHP_URL_SCHEME), ['http','https'],true);}
function gethostbynamel($host) {return $host === 'docs.example.test' ? ($GLOBALS['addresses'] ?? ['93.184.216.34']) : false;}
function dns_get_record($host,$type) {return $host === 'docs.example.test' ? ($GLOBALS['ipv6'] ?? []) : [];}
function curl_errno($ch) {return $ch->response['errno'] ?? 0;}
function curl_init() {return new \stdClass();}
function curl_setopt_array($ch,$options) {$ch->options=$options;return true;}
function curl_exec($ch) {
 $GLOBALS['calls'][]=$ch->options;
 $ch->response = array_shift($GLOBALS['responses']);
 return $ch->response['body'];
}
function curl_getinfo($ch,$key) {return $key===CURLINFO_RESPONSE_CODE ? $ch->response['status'] : $ch->response['redirect'];}
check(caPublicConnectTargets('https://docs.example.test/readme')===['docs.example.test:443:93.184.216.34:443'],'DNS answer is pinned');
check(caPublicConnectTargets('https://missing.example.test/readme')===[],'unresolved hostname refused');
check(caPublicConnectTargets('file:///readme')===[],'non-HTTP scheme refused');
$ch=null;$GLOBALS['calls']=[];
$GLOBALS['responses']=[['status'=>302,'redirect'=>'https://docs.example.test/new','body'=>'redirect'],['status'=>200,'redirect'=>'','body'=>'readme']];
check(caCurlExecPublic($ch,[],'https://docs.example.test/old')==='readme','public redirects followed explicitly');
check(count($GLOBALS['calls'])===2,'one request per validated hop');
foreach ($GLOBALS['calls'] as $options) {
 check($options[CURLOPT_FOLLOWLOCATION]===false,'libcurl automatic redirects disabled');
 check($options[CURLOPT_CONNECT_TO]===['docs.example.test:443:93.184.216.34:443'],'connection uses checked IP');
 check($options[CURLOPT_HTTPPROXYTUNNEL]===true,'proxy uses a pinned tunnel destination');
}
$GLOBALS['calls']=[];
$GLOBALS['responses']=[['status'=>302,'redirect'=>'https://missing.example.test/new','body'=>'redirect']];
check(caCurlExecPublic($ch,[],'https://docs.example.test/old')===false,'unresolved redirect fails closed');
check(count($GLOBALS['calls'])===1,'invalid next hop is never contacted');
$GLOBALS['calls']=[];
$GLOBALS['responses']=array_fill(0,6,['status'=>302,'redirect'=>'https://docs.example.test/again','body'=>'redirect']);
check(caCurlExecPublic($ch,[],'https://docs.example.test/old')===false,'redirect count is bounded');
check(count($GLOBALS['calls'])===6,'initial request plus five redirects maximum');

$GLOBALS['addresses']=['93.184.216.34','93.184.216.35'];
$GLOBALS['ipv6']=[['ipv6'=>'2606:4700:4700::1111']];
$targets=caPublicConnectTargets('https://docs.example.test/readme');
check(count($targets)===3,'A and AAAA candidates retained together');
$GLOBALS['calls']=[];
$GLOBALS['responses']=[['body'=>false,'errno'=>CURLE_COULDNT_CONNECT],['body'=>false,'errno'=>CURLE_OPERATION_TIMEDOUT],['body'=>'readme','status'=>200]];
check(caCurlExecPublic($ch,[CURLOPT_TIMEOUT=>12],'https://docs.example.test/readme')==='readme','failed A candidates fall through to reachable AAAA');
check(array_column($GLOBALS['calls'],CURLOPT_CONNECT_TO)===array_map(fn($t)=>[$t],$targets),'every attempt uses its validated pin');
check($GLOBALS['calls'][0][CURLOPT_CONNECTTIMEOUT]===4,'first candidate reserves connection time for alternatives');
check(max(array_column($GLOBALS['calls'],CURLOPT_TIMEOUT))<=12,'attempts retain shared deadline');
$GLOBALS['calls']=[];$GLOBALS['responses']=[['body'=>false,'errno'=>CURLE_HTTP_RETURNED_ERROR]];
check(caCurlExecPublic($ch,[],'https://docs.example.test/readme')===false && count($GLOBALS['calls'])===1,'HTTP errors do not retry other addresses');
