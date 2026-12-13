<?php
namespace CAAuditTransport;
// Mock DNS and transport: these checks never connect to any destination.
$source = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/helpers.php');
foreach (['caPublicConnectTarget','caCurlExecPublic','caIsPrivateOrLoopbackHost'] as $name) {
 if (!preg_match('/^function '.$name.'\\(.*?^}/ms', $source, $match)) {
  fwrite(STDERR, "FAIL: public destination transport is missing\n"); exit(1);
 }
 eval('namespace CAAuditTransport;'.$match[0]);
}
function check($ok,$label) {if (!$ok) throw new \RuntimeException($label); echo "PASS: $label\n";}
function caIsPublicHttpUrl($url) {return in_array(parse_url($url, PHP_URL_SCHEME), ['http','https'],true);}
function gethostbynamel($host) {return $host === 'docs.example.test' ? ['93.184.216.34'] : false;}
function dns_get_record($host,$type) {return [];}
function curl_init() {return new \stdClass();}
function curl_setopt_array($ch,$options) {$ch->options=$options;return true;}
function curl_exec($ch) {
 $GLOBALS['calls'][]=$ch->options;
 $ch->response = array_shift($GLOBALS['responses']);
 return $ch->response['body'];
}
function curl_getinfo($ch,$key) {return $key===CURLINFO_RESPONSE_CODE ? $ch->response['status'] : $ch->response['redirect'];}
check(caPublicConnectTarget('https://docs.example.test/readme')==='docs.example.test:443:93.184.216.34:443','DNS answer is pinned');
check(caPublicConnectTarget('https://missing.example.test/readme')===false,'unresolved hostname refused');
check(caPublicConnectTarget('file:///readme')===false,'non-HTTP scheme refused');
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
